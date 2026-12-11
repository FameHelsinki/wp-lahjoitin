<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Error;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use SensitiveParameter;
use wpdb;

/**
 * Execute an entire transaction on the original connection. wpdb::query()
 * can retry an individual statement on a new connection after a disconnect.
 */
final class Transaction
{
    private readonly int $threadId;

    public function __construct(
        private wpdb $db,
        private mysqli $connection,
        private ?string $database = null,
    ) {
        $this->threadId = $connection->thread_id;
    }

    /** Return affected rows, or false on a failed command. */
    public function execute(string $sql): int|false
    {
        $result = $this->query($sql);
        if ($result instanceof mysqli_result) {
            $result->free();
            return false;
        }
        return $result === true ? $this->connection->affected_rows : false;
    }

    /** @return list<array<string, mixed>>|false */
    public function rows(string $sql): array|false
    {
        $result = $this->query($sql);
        if (!$result instanceof mysqli_result) {
            return false;
        }

        try {
            return $result->fetch_all(MYSQLI_ASSOC);
        } finally {
            $result->free();
        }
    }

    /** @return array<string, mixed>|null */
    public function row(string $sql): ?array
    {
        $rows = $this->rows($sql);
        return $rows === false ? null : ($rows[0] ?? null);
    }

    public function saveEventBody(
        string $table,
        int $rowId,
        ?string $campaign,
        #[SensitiveParameter] string $payload,
        string $status,
    ): bool {
        try {
            if (!$this->isCurrentConnection()) {
                return false;
            }

            // Keep the body out of wpdb, the query filter and SQL diagnostics in WordPress.
            $sql = $this->db->prepare(
                "UPDATE %i SET campaign = ?, payload = ?, status = ? WHERE id = ? AND status = 'storing'",
                $table,
            );
            $saved = $this->connection->execute_query($sql, [$campaign, $payload, $status, $rowId]);
            return $saved === true && $this->connection->affected_rows === 1;
        } catch (mysqli_sql_exception | Error) {
            return false;
        }
    }

    public function rollback(): void
    {
        try {
            // Always roll back the original connection, never a new wpdb connection.
            if ($this->connection->thread_id === $this->threadId) {
                $this->connection->rollback();
            }
        } catch (mysqli_sql_exception | Error) {
            // The original connection is gone. The server rolls back its work.
        }
    }

    private function query(string $sql): mysqli_result|bool
    {
        try {
            // Keep ordinary WordPress query filtering for metadata and control statements.
            $sql = apply_filters('query', $sql);
            if (!is_string($sql) || $sql === '' || !$this->isCurrentConnection()) {
                return false;
            }

            return $this->connection->query($this->db->remove_placeholder_escape($sql));
        } catch (mysqli_sql_exception | Error) {
            return false;
        }
    }

    private function isCurrentConnection(): bool
    {
        return $this->db->__get('dbh') === $this->connection
            && $this->connection->thread_id === $this->threadId
            && ($this->database === null || DatabaseConnection::writableDatabase($this->connection) === $this->database);
    }
}
