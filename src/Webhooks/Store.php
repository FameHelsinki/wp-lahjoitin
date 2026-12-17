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

    /**
     * Keep wpdb from printing a receipt query to the response or PHP error log.
     *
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

        $collation = $this->db->get_charset_collate();
        $sql = $this->db->prepare(
            "CREATE TABLE IF NOT EXISTS %i (
                event_key char(64) CHARACTER SET ascii NOT NULL,
                listener varbinary(64) NOT NULL,
                organization_key char(64) CHARACTER SET ascii NOT NULL,
                event_id varbinary(255) NOT NULL,
                type varbinary(64) NOT NULL,
                received_at datetime NOT NULL,
                status varchar(8) CHARACTER SET ascii NOT NULL,
                token varbinary(36) DEFAULT NULL,
                PRIMARY KEY (event_key, listener),
                KEY received_at (received_at),
                KEY organization_time (organization_key, received_at)
            ) ENGINE=InnoDB {$collation}",
            $this->table(),
        );
        if ($this->withoutErrors(fn () => $this->db->query($sql)) === false) {
            return false;
        }
        $this->withoutErrors(fn () => update_option(self::SCHEMA_OPTION, '1', false));
        return $this->hasStorage();
    }

    private function key(Event $event): string
    {
        return hash('sha256', hash('sha256', $event->organizationSlug()) . $event->id());
    }

    /**
     * @return array<string,string>|null|false The original listener states, null for a new event, or false on a storage error.
     */
    public function existing(Event $event): array|null|false
    {
        // Check the writer: a missing row on a lagging replica cannot justify a permanent 200 ignored.
        // Toggle only the receipt's unused token so even a reissued UPDATE counts a matched row.
        $sql = $this->db->prepare(
            "UPDATE %i SET token = IF(token IS NULL, 'seen', NULL) WHERE event_key = %s AND listener = ''",
            $this->table(), $this->key($event),
        );
        $matched = $this->withoutErrors(fn () => $this->db->query($sql));
        return match ($matched) {
            0 => null,
            1 => $this->listenerStates($event),
            default => false,
        };
    }

    /**
     * Freeze the listener list on the first delivery. The empty listener name is reserved for
     * the event receipt. Inserting that row and all listener rows in one InnoDB statement
     * prevents overlapping first deliveries from combining two different listener lists.
     *
     * @param list<string> $names
     * @return array<string,string>|false Listener names mapped to pending, running, failed or done.
     */
    public function begin(Event $event, array $names): array|false
    {
        $table = $this->table();
        $key = $this->key($event);
        $plan = implode(' UNION ALL ', array_merge(["SELECT '' AS listener"], array_fill(0, count($names), 'SELECT %s')));
        $sql = $this->db->prepare(
            "INSERT INTO %i (event_key, listener, organization_key, event_id, type, received_at, status)
             SELECT %s, plan.listener, %s, %s, %s, %s, IF(plan.listener = '', 'receipt', 'pending')
             FROM ({$plan}) AS plan
             LEFT JOIN %i AS existing ON existing.event_key = %s AND existing.listener = ''
             WHERE existing.event_key IS NULL",
            [$table, $key, hash('sha256', $event->organizationSlug()), $event->id(), $event->type(),
                gmdate('Y-m-d H:i:s', $event->receivedAt()->getTimestamp()), ...$names, $table, $key],
        );
        // A concurrent delivery may have created the receipt even if this INSERT failed.
        // The following read confirms the receipt and its original listener list in either case.
        $this->withoutErrors(fn () => $this->db->query($sql));

        return $this->listenerStates($event);
    }

    /** @return array<string,string>|false */
    private function listenerStates(Event $event): array|false
    {
        $sql = $this->db->prepare(
            'SELECT listener, status FROM %i WHERE event_key = %s AND type = %s ORDER BY listener',
            $this->table(), $this->key($event), $event->type(),
        );
        $rows = $this->withoutErrors(fn () => $this->db->get_results($sql, ARRAY_A));
        $states = array_column($rows ?? [], 'status', 'listener');
        if (($states[''] ?? null) !== 'receipt') {
            // A lagging replica can miss the whole commit. Only an actual receipt proves an empty plan.
            return false;
        }
        unset($states['']);
        return $states;
    }

    /** The caller generates a fresh token for each attempt, including concurrent deliveries. */
    public function claim(Event $event, string $listener, string $token): bool
    {
        $sql = $this->db->prepare(
            "UPDATE %i SET status = 'running', token = %s
             WHERE event_key = %s AND listener = %s AND status IN ('pending', 'failed')",
            $this->table(), $token, $this->key($event), $listener,
        );
        $changed = $this->withoutErrors(fn () => $this->db->query($sql));
        // wpdb can reconnect and repeat the UPDATE after the first write succeeded.
        return $changed === 1 || ($changed === 0 && $this->hasOutcome($event, $listener, $token, 'running'));
    }

    public function finish(Event $event, string $listener, string $token, bool $success): bool
    {
        $status = $success ? 'done' : 'failed';
        $sql = $this->db->prepare(
            "UPDATE %i SET status = %s WHERE event_key = %s AND listener = %s AND status = 'running' AND token = %s",
            $this->table(), $status, $this->key($event), $listener, $token,
        );
        $changed = $this->withoutErrors(fn () => $this->db->query($sql));
        return $changed === 1 || ($changed === 0 && $this->hasOutcome($event, $listener, $token, $status));
    }

    private function hasOutcome(Event $event, string $listener, string $token, string $status): bool
    {
        $sql = $this->db->prepare(
            'SELECT token FROM %i WHERE event_key = %s AND listener = %s AND status = %s AND token = %s',
            $this->table(), $this->key($event), $listener, $status, $token,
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
             GROUP BY event_key, event_id, type, received_at
             ORDER BY received_at DESC, event_key LIMIT 50",
            $this->table(), hash('sha256', $organizationSlug),
        );
        return $this->withoutErrors(fn () => $this->db->get_results($sql, ARRAY_A));
    }

    public function cleanup(): bool
    {
        $sql = $this->db->prepare(
            'DELETE FROM %i WHERE received_at < %s',
            $this->table(), gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS),
        );
        return $this->withoutErrors(fn () => $this->db->query($sql)) !== false;
    }

    public function drop(): void
    {
        $sql = $this->db->prepare('DROP TABLE IF EXISTS %i', $this->table());
        if ($this->withoutErrors(fn () => $this->db->query($sql)) !== false) {
            delete_option(self::SCHEMA_OPTION);
        }
    }
}
