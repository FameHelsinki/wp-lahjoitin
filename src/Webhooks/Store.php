<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use Error;
use InvalidArgumentException;
use mysqli_sql_exception;
use SensitiveParameter;
use WP_Error;
use wpdb;

/**
 * Stores accepted events and the listener work needed to process them.
 *
 * Action Scheduler can wake workers at any time. The work rows, rather than
 * the scheduler history, decide what can run and which attempt owns a result.
 */
final class Store
{
    public const SCHEMA_OPTION = 'fame_lahjoitukset_webhooks_schema_version';
    public const CLEANUP_INTERVAL_SECONDS = DAY_IN_SECONDS;

    /**
     * How long a listener that stopped without a confirmed outcome stays
     * protected from a manual retry. A late result for the same attempt,
     * including a deferred result write, can still land during this time.
     */
    public const REVIEW_HOLD_SECONDS = 3600;

    private const SCHEMA_VERSION = '2';
    private const LEASE_SECONDS = 600;
    private const PAYLOAD_RETENTION_DAYS = 7;
    private const FAILURE_NOTICE_BATCH_SIZE = 50;

    private readonly wpdb $db;

    public function __construct(?wpdb $database = null)
    {
        global $wpdb;
        $this->db = $database ?? $wpdb;
    }

    public function hasStorage(): bool
    {
        return get_option(self::SCHEMA_OPTION) !== false;
    }

    public function install(): bool
    {
        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION) {
            return true;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $events = $this->eventsTable();
        $jobs = $this->jobsTable();
        $notices = $this->noticesTable();
        $collation = $this->db->get_charset_collate();

        return $this->withoutErrors(function () use ($events, $jobs, $notices, $collation): bool {
            dbDelta("CREATE TABLE {$events} (
                id bigint unsigned NOT NULL AUTO_INCREMENT,
                event_id varbinary(255) NOT NULL,
                type varchar(64) NOT NULL,
                campaign varchar(191) NULL,
                payload longtext NULL,
                status varchar(16) NOT NULL,
                received_at datetime NOT NULL,
                processed_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY event_id (event_id),
                KEY received_at (received_at),
                KEY status_received_at (status, received_at)
            ) ENGINE=InnoDB {$collation};
            CREATE TABLE {$jobs} (
                event_row_id bigint unsigned NOT NULL,
                listener varbinary(64) NOT NULL,
                status varchar(16) NOT NULL,
                attempts int unsigned NOT NULL DEFAULT 0,
                available_at datetime NOT NULL,
                lease_until datetime NULL,
                token varchar(36) NULL,
                error_code varchar(64) NULL,
                PRIMARY KEY  (event_row_id, listener),
                KEY status_available_at (status, available_at),
                KEY status_lease_until (status, lease_until)
            ) ENGINE=InnoDB {$collation};
            CREATE TABLE {$notices} (
                id bigint unsigned NOT NULL AUTO_INCREMENT,
                event_row_id bigint unsigned NOT NULL,
                listener varbinary(64) NOT NULL,
                token varbinary(36) NOT NULL,
                error_code varchar(64) NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY token (token),
                KEY event_row_id (event_row_id)
            ) ENGINE=InnoDB {$collation};");

            $installed = $this->withWriter(function (Transaction $writer) use ($events, $jobs, $notices): bool {
                foreach ([$events, $jobs, $notices] as $table) {
                    $row = $writer->row($this->db->prepare(
                        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                        $table,
                    ));
                    if (($row['ENGINE'] ?? null) !== 'InnoDB') {
                        return false;
                    }
                }
                return true;
            });
            if (!$installed) {
                return false;
            }

            update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
            return true;
        });
    }

    /**
     * Persist the event and its complete listener plan in one transaction.
     *
     * @param list<string> $listeners
     * @return int|false Event row ID, zero for a duplicate, or false for a write failure.
     */
    public function accept(Event $event, #[SensitiveParameter] string $payload, array $listeners): int|false
    {
        return $this->transaction(function (Transaction $transaction) use ($event, $payload, $listeners): int|false {
            $received = gmdate('Y-m-d H:i:s', $event->receivedAt()->getTimestamp());
            // Claim the ID without binding the donor payload. Check the locked
            // row instead of affected rows, which can include no-op updates.
            if ($transaction->execute($this->db->prepare(
                "INSERT INTO %i (event_id, type, status, received_at)
                VALUES (%s, %s, 'storing', %s) ON DUPLICATE KEY UPDATE id = id",
                $this->eventsTable(),
                $event->id(),
                $event->type(),
                $received,
            )) === false) {
                return false;
            }

            /** @var array{id:int|string,status:string}|null $row */
            $row = $transaction->row($this->db->prepare(
                'SELECT id, status FROM %i WHERE event_id = %s FOR UPDATE',
                $this->eventsTable(),
                $event->id(),
            ));
            if ($row === null) {
                return false;
            }
            if ($row['status'] !== 'storing') {
                return 0;
            }

            $rowId = (int) $row['id'];
            if (!$this->insertJobs($transaction, $rowId, $listeners, $received)) {
                return false;
            }

            $updated = $transaction->saveEventBody(
                $this->eventsTable(),
                $rowId,
                $event->campaign(),
                $payload,
                $listeners === [] ? 'waiting_listener' : 'queued',
            );
            return $updated ? $rowId : false;
        });
    }

    public function waitingType(string $eventId): ?string
    {
        return $this->withoutErrors(function () use ($eventId): ?string {
            $type = $this->db->get_var($this->db->prepare(
                "SELECT type FROM %i
                WHERE event_id = %s AND status = 'waiting_listener' AND payload IS NOT NULL AND received_at > %s",
                $this->eventsTable(),
                $eventId,
                self::payloadCutoff(),
            ));
            return is_string($type) ? $type : null;
        });
    }

    /** @param list<string> $listeners */
    public function queueWaiting(string $eventId, array $listeners): ?int
    {
        if ($listeners === []) {
            return null;
        }

        $rowId = $this->transaction(function (Transaction $transaction) use ($eventId, $listeners): int|false {
            $row = $transaction->row($this->db->prepare(
                "SELECT id FROM %i
                WHERE event_id = %s AND status = 'waiting_listener' AND payload IS NOT NULL AND received_at > %s
                FOR UPDATE",
                $this->eventsTable(),
                $eventId,
                self::payloadCutoff(),
            ));
            if ($row === null || !$this->insertJobs($transaction, (int) $row['id'], $listeners, gmdate('Y-m-d H:i:s'))) {
                return false;
            }

            $id = (int) $row['id'];
            return $this->markQueued($transaction, $id) ? $id : false;
        });

        return $rowId === false ? null : $rowId;
    }

    /** @param list<string> $listeners */
    private function insertJobs(Transaction $transaction, int $rowId, array $listeners, string $availableAt): bool
    {
        foreach ($listeners as $listener) {
            if ($transaction->execute($this->db->prepare(
                "INSERT INTO %i (event_row_id, listener, status, available_at) VALUES (%d, %s, 'pending', %s)",
                $this->jobsTable(),
                $rowId,
                $listener,
                $availableAt,
            )) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<array{event_row_id:int, listener:string}>
     */
    public function dueJobs(?int $rowId = null, int $limit = 100): array
    {
        return $this->withoutErrors(function () use ($rowId, $limit): array {
            $sql = "SELECT jobs.event_row_id, jobs.listener
                    FROM %i AS jobs INNER JOIN %i AS events ON events.id = jobs.event_row_id
                    WHERE jobs.status = 'pending' AND jobs.available_at <= %s AND events.received_at > %s";
            $args = [$this->jobsTable(), $this->eventsTable(), gmdate('Y-m-d H:i:s'), self::payloadCutoff()];
            if ($rowId !== null) {
                $sql .= ' AND jobs.event_row_id = %d';
                $args[] = $rowId;
            }
            $args[] = $limit;

            /** @var list<array{event_row_id:int|string, listener:string}>|null $rows */
            $rows = $this->db->get_results($this->db->prepare(
                $sql . ' ORDER BY jobs.available_at, jobs.event_row_id, jobs.listener LIMIT %d',
                $args,
            ), ARRAY_A);
            return array_map(
                static fn(array $row): array => [
                    'event_row_id' => (int) $row['event_row_id'],
                    'listener' => $row['listener'],
                ],
                $rows ?? [],
            );
        });
    }

    /**
     * @return array{attempts:int, token:string}|null
     */
    public function claimJob(int $rowId, string $listener): ?array
    {
        return $this->withoutErrors(function () use ($rowId, $listener): ?array {
            $now = time();
            $token = wp_generate_uuid4();
            $claimed = $this->db->query($this->db->prepare(
                "UPDATE %i AS jobs INNER JOIN %i AS events ON events.id = jobs.event_row_id
                SET jobs.status = 'claimed', jobs.attempts = jobs.attempts + 1, jobs.token = %s, jobs.lease_until = %s
                WHERE jobs.event_row_id = %d AND jobs.listener = %s AND jobs.status = 'pending'
                AND jobs.available_at <= %s AND events.received_at > %s",
                $this->jobsTable(),
                $this->eventsTable(),
                $token,
                gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS),
                $rowId,
                $listener,
                gmdate('Y-m-d H:i:s', $now),
                self::payloadCutoff(),
            ));

            if ($claimed !== 1) {
                return null;
            }

            $attempts = $this->db->get_var($this->db->prepare(
                'SELECT attempts FROM %i WHERE event_row_id = %d AND listener = %s AND token = %s',
                $this->jobsTable(),
                $rowId,
                $listener,
                $token,
            ));
            return $attempts === null ? null : ['attempts' => (int) $attempts, 'token' => $token];
        });
    }

    public function startJob(int $rowId, string $listener, string $token): bool
    {
        return $this->withoutErrors(function () use ($rowId, $listener, $token): bool {
            $now = time();
            return $this->db->query($this->db->prepare(
                "UPDATE %i AS jobs INNER JOIN %i AS events ON events.id = jobs.event_row_id
                SET jobs.status = 'running', jobs.lease_until = %s
                WHERE jobs.event_row_id = %d AND jobs.listener = %s AND jobs.token = %s
                AND jobs.status = 'claimed' AND jobs.lease_until > %s
                AND events.received_at > %s AND events.payload IS NOT NULL",
                $this->jobsTable(),
                $this->eventsTable(),
                gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS),
                $rowId,
                $listener,
                $token,
                gmdate('Y-m-d H:i:s', $now),
                self::payloadCutoff(),
            )) === 1;
        });
    }

    /**
     * @return list<array{event_row_id:int,event_id:string,type:string,
     *     listener:string,attempts:int,token:string,status:'claimed'|'running'}>
     */
    public function expiredJobs(int $limit = 100): array
    {
        return $this->withoutErrors(function () use ($limit): array {
            /** @var list<array{event_row_id:int|string,event_id:string,type:string,
             *     listener:string,attempts:int|string,token:string,status:'claimed'|'running'}>|null $rows */
            $rows = $this->db->get_results($this->db->prepare(
                "SELECT jobs.event_row_id, jobs.listener, jobs.attempts, jobs.token, jobs.status,
                events.event_id, events.type
                FROM %i AS jobs INNER JOIN %i AS events ON events.id = jobs.event_row_id
                WHERE jobs.status IN ('claimed', 'running') AND jobs.lease_until <= %s AND jobs.token IS NOT NULL
                ORDER BY jobs.lease_until, jobs.event_row_id, jobs.listener LIMIT %d",
                $this->jobsTable(),
                $this->eventsTable(),
                gmdate('Y-m-d H:i:s'),
                $limit,
            ), ARRAY_A);

            return array_map(
                static fn(array $row): array => [
                    'event_row_id' => (int) $row['event_row_id'],
                    'event_id' => $row['event_id'],
                    'type' => $row['type'],
                    'listener' => $row['listener'],
                    'attempts' => (int) $row['attempts'],
                    'token' => $row['token'],
                    'status' => $row['status'],
                ],
                $rows ?? [],
            );
        });
    }

    public function finishJob(
        int $rowId,
        string $listener,
        string $token,
        string $status,
        ?string $code = null,
        int $delay = 0,
        ?string $from = null,
    ): bool {
        $from ??= 'running';
        if (!in_array($status, ['pending', 'done', 'failed', 'needs_review'], true)
            || !in_array($from, ['claimed', 'running'], true)
        ) {
            throw new InvalidArgumentException('Invalid webhook job status.');
        }

        return $this->transaction(function (Transaction $transaction) use ($rowId, $listener, $token, $status, $code, $delay, $from): bool {
            // Serialize listener completions so the parent status reflects all jobs.
            $event = $this->lockEvent($transaction, $rowId);
            if ($event === null) {
                return false;
            }
            $cutoff = self::payloadCutoff();
            if ($status === 'pending' && $event['received_at'] <= $cutoff) {
                $status = 'failed';
                $code = 'payload_expired';
            }

            // A late result for the same attempt resolves its review. A manual
            // retry clears the token and transfers ownership to a new attempt.
            $late = $from === 'running' && $status !== 'needs_review' ? 'needs_review' : $from;
            $updated = $transaction->execute($this->db->prepare(
                "UPDATE %i SET status = %s, available_at = %s, lease_until = NULL,
                token = CASE WHEN %s = 'needs_review' THEN token ELSE NULL END, error_code = NULLIF(%s, '')
                WHERE event_row_id = %d AND listener = %s AND token = %s AND status IN (%s, %s)",
                $this->jobsTable(),
                $status,
                gmdate('Y-m-d H:i:s', time() + max($delay, 0)),
                $status,
                $code ?? '',
                $rowId,
                $listener,
                $token,
                $from,
                $late,
            ));

            if ($updated !== 1) {
                return false;
            }

            if ($status === 'failed' && $transaction->execute($this->db->prepare(
                'INSERT INTO %i (event_row_id, listener, token, error_code) VALUES (%d, %s, %s, %s)',
                $this->noticesTable(),
                $rowId,
                $listener,
                $token,
                $code ?? '',
            )) !== 1) {
                return false;
            }

            /** @var array{active:int|string, failed:int|string, review:int|string}|null $counts */
            $counts = $transaction->row($this->db->prepare(
                "SELECT SUM(status IN ('pending', 'claimed', 'running')) AS active,
                SUM(status = 'failed') AS failed, SUM(status = 'needs_review') AS review
                FROM %i WHERE event_row_id = %d",
                $this->jobsTable(),
                $rowId,
            ));
            if ($counts === null) {
                return false;
            }
            if ((int) $counts['active'] > 0) {
                // A late result can return a reviewed job to the queue.
                return $this->markQueued($transaction, $rowId);
            }

            $parentStatus = match (true) {
                (int) $counts['review'] > 0 => 'needs_review',
                (int) $counts['failed'] > 0 => 'failed',
                default => 'done',
            };
            return $transaction->execute($this->db->prepare(
                "UPDATE %i SET status = %s, processed_at = %s,
                payload = CASE WHEN %s = 'done' OR received_at <= %s THEN NULL ELSE payload END
                WHERE id = %d",
                $this->eventsTable(),
                $parentStatus,
                gmdate('Y-m-d H:i:s'),
                $parentStatus,
                $cutoff,
                $rowId,
            )) !== false;
        });
    }

    /**
     * List unclaimed terminal failure notices for retained event rows.
     *
     * @return list<array{id:int,event_id:string,type:string,listener:string,error_code:string}>
     */
    public function pendingFailureNotices(?string $attemptToken = null): array
    {
        $notices = $this->withWriter(function (Transaction $writer) use ($attemptToken): array {
            $sql = 'SELECT notices.id, events.event_id, events.type, notices.listener, notices.error_code
                    FROM %i AS notices INNER JOIN %i AS events ON events.id = notices.event_row_id';
            $notices = $this->noticesTable();
            $events = $this->eventsTable();
            /** @var list<array{id:int|string,event_id:string,type:string,listener:string,error_code:string}>|false $rows */
            $rows = $writer->rows(
                $attemptToken === null
                    ? $this->db->prepare($sql . ' ORDER BY notices.id LIMIT %d', $notices, $events, self::FAILURE_NOTICE_BATCH_SIZE)
                    : $this->db->prepare($sql . ' WHERE notices.token = %s', $notices, $events, $attemptToken),
            );
            return array_map(
                static fn(array $row): array => [
                    'id' => (int) $row['id'],
                    'event_id' => $row['event_id'],
                    'type' => $row['type'],
                    'listener' => $row['listener'],
                    'error_code' => $row['error_code'],
                ],
                $rows ?: [],
            );
        });
        return $notices ?: [];
    }

    public function takeFailureNotice(int $id): bool
    {
        // Commit the claim before returning it to a worker that invokes a hook.
        return $this->transaction(fn (Transaction $transaction): bool => $transaction->execute($this->db->prepare(
            'DELETE notices FROM %i AS notices INNER JOIN %i AS events ON events.id = notices.event_row_id
            WHERE notices.id = %d',
            $this->noticesTable(),
            $this->eventsTable(),
            $id,
        )) === 1);
    }

    /**
     * Whether this attempt still owns a started job. Null when the row could not be read.
     */
    public function ownsJob(int $rowId, string $listener, string $token): ?bool
    {
        return $this->withWriter(function (Transaction $writer) use ($rowId, $listener, $token): ?bool {
            $rows = $writer->rows($this->db->prepare(
                "SELECT 1 FROM %i WHERE event_row_id = %d AND listener = %s AND token = %s
                AND status IN ('running', 'needs_review')",
                $this->jobsTable(),
                $rowId,
                $listener,
                $token,
            ));
            return $rows === false ? null : count($rows) === 1;
        });
    }

    public function loadEvent(int $rowId): Event|WP_Error|null
    {
        $rows = $this->withWriter(function (Transaction $writer) use ($rowId): array|false {
            return $writer->rows($this->db->prepare(
                'SELECT payload, received_at FROM %i WHERE id = %d AND received_at > %s',
                $this->eventsTable(),
                $rowId,
                self::payloadCutoff(),
            ));
        });
        if ($rows === false || $rows === null) {
            return new WP_Error('payload_read_failed');
        }
        $row = $rows[0] ?? null;
        if (!is_string($row['payload'] ?? null) || !is_string($row['received_at'] ?? null)) {
            return null;
        }

        try {
            return Event::fromBody($row['payload'], new DateTimeImmutable($row['received_at'], new DateTimeZone('UTC')));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Requeue jobs only if the event still has the status the operator saw.
     *
     * @param (callable(int, string, string): bool)|null $canRetryReview
     */
    public function retryFailed(
        string $eventId,
        string $expectedStatus = 'failed',
        ?callable $canRetryReview = null,
    ): ?int
    {
        if (!in_array($expectedStatus, ['failed', 'needs_review'], true)
            || ($expectedStatus === 'needs_review' && $canRetryReview === null)
        ) {
            return null;
        }

        $rowId = $this->transaction(function (Transaction $transaction) use ($eventId, $expectedStatus, $canRetryReview): int|false {
            $row = $transaction->row($this->db->prepare(
                "SELECT id FROM %i
                WHERE event_id = %s AND status = %s AND payload IS NOT NULL AND received_at > %s FOR UPDATE",
                $this->eventsTable(),
                $eventId,
                $expectedStatus,
                self::payloadCutoff(),
            ));
            if ($row === null) {
                return false;
            }

            $id = (int) $row['id'];
            $now = gmdate('Y-m-d H:i:s');
            if ($expectedStatus === 'needs_review' && !$this->canRetryReview($transaction, $id, $now, $canRetryReview)) {
                return false;
            }

            $changed = $transaction->execute($this->db->prepare(
                "UPDATE %i SET status = 'pending', attempts = 0, available_at = %s,
                token = NULL, lease_until = NULL, error_code = NULL
                WHERE event_row_id = %d
                AND (status = 'failed' OR (status = %s AND available_at <= %s))",
                $this->jobsTable(),
                $now,
                $id,
                $expectedStatus,
                $now,
            ));
            if ($changed === false || $changed === 0) {
                return false;
            }

            return $this->markQueued($transaction, $id) ? $id : false;
        });

        return $rowId === false ? null : $rowId;
    }

    /** @param callable(int, string, string): bool $canRetryReview */
    private function canRetryReview(Transaction $transaction, int $id, string $now, callable $canRetryReview): bool
    {
        /** @var list<array{listener:string, token:?string, available_at:string}>|false $jobs */
        $jobs = $transaction->rows($this->db->prepare(
            "SELECT listener, token, available_at FROM %i WHERE event_row_id = %d AND status = 'needs_review'",
            $this->jobsTable(),
            $id,
        ));
        if ($jobs === false || $jobs === []) {
            return false;
        }

        foreach ($jobs as $job) {
            // Hold the parent lock while checking for pending result recording.
            if ($job['available_at'] > $now || $job['token'] === null
                || !$canRetryReview($id, $job['listener'], $job['token'])
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Serialize deferring a result with an operator's decision to retry the job.
     *
     * @param callable(): bool $operation
     */
    public function whileJobOwned(int $rowId, string $listener, string $token, callable $operation): bool
    {
        return $this->transaction(function (Transaction $transaction) use ($rowId, $listener, $token, $operation): bool {
            if ($this->lockEvent($transaction, $rowId) === null) {
                return false;
            }

            $row = $transaction->row($this->db->prepare(
                "SELECT 1 FROM %i WHERE event_row_id = %d AND listener = %s AND token = %s
                AND status IN ('running', 'needs_review')",
                $this->jobsTable(),
                $rowId,
                $listener,
                $token,
            ));

            return $row !== null && $operation();
        });
    }

    /** @return array{received_at:string}|null */
    private function lockEvent(Transaction $transaction, int $rowId): ?array
    {
        /** @var array{received_at:string}|null $row */
        $row = $transaction->row($this->db->prepare(
            'SELECT received_at FROM %i WHERE id = %d FOR UPDATE',
            $this->eventsTable(),
            $rowId,
        ));
        return $row;
    }

    private function markQueued(Transaction $transaction, int $rowId): bool
    {
        return $transaction->execute($this->db->prepare(
            "UPDATE %i SET status = 'queued', processed_at = NULL WHERE id = %d AND status <> 'queued'",
            $this->eventsTable(),
            $rowId,
        )) !== false;
    }

    /**
     * @return list<array{id:int, event_id:string, type:string, campaign:?string, status:string,
     *     received_at:string, processed_at:?string, payload_available:bool, review_until:?string}>
     */
    public function recentEvents(string $status = '', int $limit = 50): array
    {
        return $this->withoutErrors(function () use ($status, $limit): array {
            $columns = "events.id, events.event_id, events.type, events.campaign, events.status,
                events.received_at, events.processed_at,
                (events.payload IS NOT NULL AND events.received_at > %s)
                    AS payload_available,
                (SELECT MAX(jobs.available_at) FROM %i AS jobs
                    WHERE jobs.event_row_id = events.id AND jobs.status = 'needs_review') AS review_until";
            $cutoff = self::payloadCutoff();
            $sql = $status === ''
                ? $this->db->prepare(
                    "SELECT {$columns} FROM %i AS events ORDER BY events.received_at DESC, events.id DESC LIMIT %d",
                    $cutoff,
                    $this->jobsTable(),
                    $this->eventsTable(),
                    $limit,
                )
                : $this->db->prepare(
                    "SELECT {$columns} FROM %i AS events WHERE events.status = %s
                    ORDER BY events.received_at DESC, events.id DESC LIMIT %d",
                    $cutoff,
                    $this->jobsTable(),
                    $this->eventsTable(),
                    $status,
                    $limit,
                );

            /** @var list<array{id:string|int, event_id:string, type:string, campaign:?string, status:string, received_at:string,
             *     processed_at:?string, payload_available:string|int, review_until:?string}>|null $rows */
            $rows = $this->db->get_results($sql, ARRAY_A);
            return array_map(
                static fn(array $row): array => [
                    ...$row,
                    'id' => (int) $row['id'],
                    'payload_available' => (bool) $row['payload_available'],
                ],
                $rows ?? [],
            );
        });
    }

    public function hasOverdueJobs(): bool
    {
        return $this->withoutErrors(function (): bool {
            $now = time();
            return $this->db->get_var($this->db->prepare(
                "SELECT 1 FROM %i AS jobs INNER JOIN %i AS events ON events.id = jobs.event_row_id
                WHERE (jobs.status = 'pending' AND jobs.available_at <= %s AND events.received_at > %s)
                OR (jobs.status IN ('claimed', 'running') AND jobs.lease_until <= %s)
                LIMIT 1",
                $this->jobsTable(),
                $this->eventsTable(),
                gmdate('Y-m-d H:i:s', $now - self::LEASE_SECONDS),
                self::payloadCutoff(),
                gmdate('Y-m-d H:i:s', $now),
            )) !== null;
        });
    }

    public function hasPayloadsDueForCleanup(): bool
    {
        return $this->withoutErrors(function (): bool {
            // Allow one scheduled cleanup and extra time for the scheduler to run it.
            $graceSeconds = self::CLEANUP_INTERVAL_SECONDS + 2 * HOUR_IN_SECONDS;
            $sql = $this->db->prepare(
                "SELECT 1 FROM %i WHERE payload IS NOT NULL AND (received_at <= %s OR status = 'done') LIMIT 1",
                $this->eventsTable(),
                self::payloadCutoff($graceSeconds),
            );

            return DatabaseConnection::withPrimaryReads($this->db, fn (): bool => $this->db->get_var($sql) !== null);
        });
    }

    public function databaseReady(): bool
    {
        return $this->withWriter(static function (Transaction $writer): bool {
            $row = $writer->row(DatabaseConnection::WRITABLE_SQL);
            return is_string($row['selected_database'] ?? null)
                && $row['selected_database'] !== ''
                && (string) ($row['writable'] ?? '') === '1';
        }) === true;
    }

    public function cleanup(): bool
    {
        $cutoff = self::payloadCutoff();
        $cleared = $this->clearPayloadsWithoutExpiringJobs($cutoff);
        $expired = $this->expirePayloads($cutoff);

        return $cleared && $expired;
    }

    /**
     * Delete event metadata past the configured log retention.
     */
    public function pruneLog(int $days): bool
    {
        return $this->withoutErrors(function () use ($days): bool {
            $events = $this->db->query($this->db->prepare(
                'DELETE events, jobs FROM %i AS events
                LEFT JOIN %i AS jobs ON jobs.event_row_id = events.id
                WHERE events.received_at <= %s',
                $this->eventsTable(),
                $this->jobsTable(),
                gmdate('Y-m-d H:i:s', time() - max(Config::MIN_LOG_DAYS, $days) * DAY_IN_SECONDS),
            )) !== false;
            $notices = $this->db->query($this->db->prepare(
                'DELETE notices FROM %i AS notices
                LEFT JOIN %i AS events ON events.id = notices.event_row_id
                WHERE events.id IS NULL',
                $this->noticesTable(),
                $this->eventsTable(),
            )) !== false;

            return $events && $notices;
        });
    }

    private function clearPayloadsWithoutExpiringJobs(string $cutoff): bool
    {
        // Keep payloads with jobs to expire in the transaction that queues their notices.
        return $this->transaction(fn (Transaction $transaction): bool => $transaction->execute($this->db->prepare(
            "UPDATE %i AS events LEFT JOIN %i AS jobs ON jobs.event_row_id = events.id
            AND jobs.status IN ('pending', 'claimed')
            SET events.payload = NULL
            WHERE events.payload IS NOT NULL AND (events.received_at <= %s OR events.status = 'done')
            AND jobs.event_row_id IS NULL",
            $this->eventsTable(),
            $this->jobsTable(),
            $cutoff,
        )) !== false);
    }

    private function expirePayloads(string $cutoff): bool
    {
        return $this->transaction(function (Transaction $transaction) use ($cutoff): bool {
            $events = $this->eventsTable();
            $jobs = $this->jobsTable();
            $batchToken = wp_generate_uuid4();

            // Mark only the jobs this update closes. The token is cleared before commit.
            $expired = $transaction->execute($this->db->prepare(
                "UPDATE %i AS events INNER JOIN %i AS jobs ON jobs.event_row_id = events.id
                AND jobs.status IN ('pending', 'claimed')
                SET events.payload = NULL, jobs.status = 'failed', jobs.token = %s, jobs.lease_until = NULL,
                jobs.error_code = 'payload_expired'
                WHERE events.received_at <= %s OR events.status = 'done'",
                $events,
                $jobs,
                $batchToken,
                $cutoff,
            ));
            if ($expired === false || ($expired > 0 && !$this->queueExpiryNotices($transaction, $batchToken))) {
                return false;
            }

            return $transaction->execute($this->db->prepare(
                "UPDATE %i AS events SET status = CASE WHEN EXISTS (
                    SELECT 1 FROM %i AS jobs WHERE jobs.event_row_id = events.id AND jobs.status = 'needs_review'
                ) THEN 'needs_review' ELSE 'failed' END, processed_at = %s
                WHERE events.received_at <= %s AND events.status IN ('queued', 'waiting_listener')
                AND NOT EXISTS (
                    SELECT 1 FROM %i AS jobs WHERE jobs.event_row_id = events.id
                    AND jobs.status IN ('pending', 'claimed', 'running')
                )",
                $events,
                $jobs,
                gmdate('Y-m-d H:i:s'),
                $cutoff,
                $jobs,
            )) !== false;
        });
    }

    private function queueExpiryNotices(Transaction $transaction, string $batchToken): bool
    {
        $jobs = $this->jobsTable();
        $lastEventRowId = 0;
        $lastListener = '';
        $inserted = 0;

        // Use explicit values for replication of the notice table's auto-increment IDs.
        do {
            /** @var list<array{event_row_id:int|string, listener:string, error_code:string}>|false $rows */
            $rows = $transaction->rows($this->db->prepare(
                "SELECT event_row_id, listener, error_code FROM %i WHERE status = 'failed' AND token = %s
                AND (event_row_id > %d OR (event_row_id = %d AND listener > %s))
                ORDER BY event_row_id, listener LIMIT %d",
                $jobs,
                $batchToken,
                $lastEventRowId,
                $lastEventRowId,
                $lastListener,
                self::FAILURE_NOTICE_BATCH_SIZE,
            ));
            if ($rows === false) {
                return false;
            }
            if ($rows === []) {
                break;
            }

            $args = [$this->noticesTable()];
            foreach ($rows as $row) {
                $lastEventRowId = (int) $row['event_row_id'];
                $lastListener = $row['listener'];
                $args[] = $lastEventRowId;
                $args[] = $lastListener;
                $args[] = substr(hash('sha256', $batchToken . ':' . $lastEventRowId . ':' . $lastListener), 0, 36);
                $args[] = $row['error_code'];
            }

            $count = count($rows);
            $placeholders = implode(', ', array_fill(0, $count, '(%d, %s, %s, %s)'));
            if ($transaction->execute($this->db->prepare(
                'INSERT INTO %i (event_row_id, listener, token, error_code) VALUES ' . $placeholders,
                $args,
            )) !== $count) {
                return false;
            }
            $inserted += $count;
        } while ($count === self::FAILURE_NOTICE_BATCH_SIZE);

        return $transaction->execute($this->db->prepare(
            "UPDATE %i SET token = NULL WHERE status = 'failed' AND token = %s",
            $jobs,
            $batchToken,
        )) === $inserted;
    }

    public function drop(): void
    {
        $this->withoutErrors(function (): void {
            $this->db->query($this->db->prepare(
                'DROP TABLE IF EXISTS %i, %i, %i',
                $this->noticesTable(),
                $this->jobsTable(),
                $this->eventsTable(),
            ));
        });
        delete_option(self::SCHEMA_OPTION);
    }

    private function eventsTable(): string
    {
        return $this->db->prefix . 'fame_lahjoitukset_webhooks_events';
    }

    private function jobsTable(): string
    {
        return $this->db->prefix . 'fame_lahjoitukset_webhooks_jobs';
    }

    private function noticesTable(): string
    {
        return $this->db->prefix . 'fame_lahjoitukset_webhooks_notices';
    }

    private static function payloadCutoff(int $graceSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::PAYLOAD_RETENTION_DAYS * DAY_IN_SECONDS - $graceSeconds);
    }

    /**
     * @template T
     * @param callable(Transaction): T $operation
     * @return T|false
     */
    private function transaction(callable $operation): mixed
    {
        return $this->withWriter(static function (Transaction $transaction) use ($operation): mixed {
            if ($transaction->execute('START TRANSACTION') === false) {
                return false;
            }

            $committed = false;
            try {
                $result = $operation($transaction);
                if ($result === false || $transaction->execute('COMMIT') === false) {
                    return false;
                }
                $committed = true;
                return $result;
            } finally {
                if (!$committed) {
                    $transaction->rollback();
                }
            }
        }) ?? false;
    }

    /**
     * @template T
     * @param callable(Transaction): T $operation
     * @return T|null
     */
    private function withWriter(callable $operation): mixed
    {
        return $this->withoutErrors(function () use ($operation): mixed {
            $handle = $this->db->__get('dbh');
            try {
                $writer = DatabaseConnection::writer(
                    $this->db,
                    [$this->eventsTable(), $this->jobsTable(), $this->noticesTable()],
                );
                if ($writer === null) {
                    return null;
                }
                try {
                    $transaction = new Transaction($this->db, $writer->handle, $writer->database);
                } catch (mysqli_sql_exception | Error) {
                    return null;
                }
                return $operation($transaction);
            } finally {
                if (DatabaseConnection::routesQueries($this->db)) {
                    $this->db->__set('dbh', $handle);
                }
            }
        });
    }

    /**
     * Keep routine database errors out of the endpoint response and PHP log.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function withoutErrors(callable $operation): mixed
    {
        $previous = $this->db->suppress_errors(true);
        try {
            return $operation();
        } finally {
            $this->db->suppress_errors($previous);
        }
    }
}
