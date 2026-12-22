<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use wpdb;

/** Records webhook and listener receipts without storing the event body. */
final class Store
{
    // Backend retries currently span about 41.5 hours.
    public const RETENTION_DAYS = 3;
    public const SCHEMA_OPTION = 'fame_lahjoitukset_webhooks_receipts_version';
    public const CLEANUP_HOOK = 'fame_lahjoitukset_webhooks_cleanup_receipts';

    private readonly wpdb $db;

    public function __construct(?wpdb $database = null)
    {
        global $wpdb;
        $this->db = $database ?? $wpdb;
    }

    private function table(): string
    {
        return $this->db->prefix . 'fame_lahjoitukset_webhooks_receipts';
    }

    /** @param list<string> $values */
    private function execute(string $sql, array $values = []): int|bool
    {
        $query = $this->db->prepare($sql, $this->table(), ...$values);
        return $this->withoutErrors(fn () => $this->db->query($query));
    }

    /**
     * @template T
     * @param callable(): T $query
     * @return T
     */
    private function withoutErrors(callable $query): mixed
    {
        $previous = $this->db->suppress_errors(true);
        try {
            return $query();
        } finally {
            $this->db->suppress_errors($previous);
        }
    }

    public function hasStorage(): bool
    {
        return get_option(self::SCHEMA_OPTION) === '1';
    }

    public function install(): bool
    {
        if ($this->hasStorage()) {
            return true;
        }

        $created = $this->execute(
            "CREATE TABLE IF NOT EXISTS %i (
                organization_key char(64) NOT NULL,
                event_id varchar(36) NOT NULL,
                listener varchar(64) NOT NULL,
                type varchar(64) NOT NULL,
                received_at datetime NOT NULL,
                status varchar(8) NOT NULL,
                token char(36) DEFAULT NULL,
                PRIMARY KEY (organization_key, event_id, listener),
                KEY received_at (received_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin"
        );
        if ($created === false) {
            return false;
        }

        $this->withoutErrors(fn () => update_option(self::SCHEMA_OPTION, '1', false));
        return $this->hasStorage();
    }

    /** @return array{string, string} Organization key and event ID. */
    private function key(Event $event): array
    {
        return [hash('sha256', $event->getOrganizationSlug()), $event->getId()];
    }

    /**
     * @param list<string>|null $names Pass null to look up an existing receipt only.
     * @return array<string,string>|null|false Listener states, null if absent, false on storage failure.
     */
    public function begin(Event $event, ?array $names): array|null|false
    {
        $states = $this->install() ? $this->listenerStates($event) : false;
        if ($states !== null || $names === null) {
            return $states;
        }

        // A shared receipt row prevents concurrent requests from combining listener lists.
        $pending = array_fill_keys($names, 'pending');
        ksort($pending, SORT_STRING);
        [$organization, $id] = $this->key($event);
        $receivedAt = gmdate('Y-m-d H:i:s', $event->getReceivedAt()->getTimestamp());
        $values = [];
        $args = [];
        foreach (['' => 'receipt'] + $pending as $listener => $status) {
            $values[] = '(%s, %s, %s, %s, %s, %s)';
            array_push($args, $organization, $id, $listener, $event->getType(), $receivedAt, $status);
        }
        $inserted = $this->execute(
            'INSERT INTO %i (organization_key, event_id, listener, type, received_at, status) VALUES ' . implode(', ', $values),
            $args,
        );
        // A competing delivery may already have stored the original listener list.
        return $inserted === count($values) ? $pending : ($this->listenerStates($event) ?? false);
    }

    /** @return array<string,string>|null|false Listener states, null if no receipt was found, or false on a storage error. */
    private function listenerStates(Event $event): array|null|false
    {
        $sql = $this->db->prepare(
            'SELECT listener, status FROM %i WHERE organization_key = %s AND event_id = %s AND type = %s ORDER BY listener',
            [$this->table(), ...$this->key($event), $event->getType()],
        );
        $rows = $this->withoutErrors(fn () => $this->db->get_results($sql, ARRAY_A));
        if ($rows === null || $this->db->last_error !== '') {
            return false;
        }
        $states = array_column($rows, 'status', 'listener');
        unset($states['']);
        return $rows === [] ? null : $states;
    }

    public function claim(Event $event, string $listener, string $token): bool
    {
        $changed = $this->execute(
            "UPDATE %i SET status = 'running', token = %s
             WHERE organization_key = %s AND event_id = %s AND listener = %s AND status IN ('pending', 'failed')",
            [$token, ...$this->key($event), $listener],
        );
        // wpdb can reconnect and repeat an UPDATE that already succeeded.
        return $changed === 1 || ($changed === 0 && $this->hasOutcome($event, $listener, $token, 'running'));
    }

    public function finish(Event $event, string $listener, string $token, bool $success): bool
    {
        $status = $success ? 'done' : 'failed';
        $changed = $this->execute(
            "UPDATE %i SET status = %s WHERE organization_key = %s AND event_id = %s
             AND listener = %s AND status = 'running' AND token = %s",
            [$status, ...$this->key($event), $listener, $token],
        );
        return $changed === 1 || ($changed === 0 && $this->hasOutcome($event, $listener, $token, $status));
    }

    private function hasOutcome(Event $event, string $listener, string $token, string $status): bool
    {
        $sql = $this->db->prepare(
            'SELECT token FROM %i WHERE organization_key = %s AND event_id = %s AND listener = %s AND status = %s',
            [$this->table(), ...$this->key($event), $listener, $status],
        );
        return $this->withoutErrors(fn () => $this->db->get_var($sql)) === $token;
    }

    /** @return list<array{received_at:string,event_id:string,type:string,status:string}> */
    public function recentEvents(string $organizationSlug): array
    {
        if (!$this->hasStorage()) {
            return [];
        }
        $sql = $this->db->prepare(
            "SELECT received_at, event_id, type, CASE
                 WHEN MAX(status = 'running') = 1 THEN 'running'
                 WHEN MAX(status = 'failed') = 1 THEN 'failed'
                 WHEN MAX(status = 'pending') = 1 THEN 'pending'
                 WHEN COUNT(*) = 1 THEN 'ignored'
                 ELSE 'done' END AS status
             FROM %i WHERE organization_key = %s
             GROUP BY event_id, type, received_at
             ORDER BY received_at DESC, event_id LIMIT 50",
            $this->table(), hash('sha256', $organizationSlug),
        );
        return $this->withoutErrors(fn () => $this->db->get_results($sql, ARRAY_A));
    }

    public function cleanup(): bool
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS);
        return $this->execute('DELETE FROM %i WHERE received_at < %s', [$cutoff]) !== false;
    }

    public function drop(): void
    {
        if ($this->execute('DROP TABLE IF EXISTS %i') !== false) {
            delete_option(self::SCHEMA_OPTION);
        }
    }
}
