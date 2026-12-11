<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Error;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use ReflectionMethod;
use wpdb;

/**
 * Selects a shared writer for the webhook tables and routes reads to the primary when needed.
 */
final class DatabaseConnection
{
    public const WRITABLE_SQL = "SELECT DATABASE() AS selected_database,
        CAST(@@global.read_only AS CHAR) IN ('0', 'OFF', 'FALSE') AS writable";

    private function __construct(public readonly mysqli $handle, public readonly ?string $database)
    {
    }

    /**
     * Resolve the writer without executing a query through wpdb. The known
     * routers use the SQL only to select the table's dataset and connection.
     *
     * @param non-empty-list<string> $tables
     */
    public static function writer(wpdb $db, array $tables): ?self
    {
        $previous = $db->__get('dbh');
        $routed = self::routesQueries($db);
        if (!$routed && get_class($db) === wpdb::class && $previous instanceof mysqli) {
            return new self($previous, null);
        }

        $showErrors = $db->hide_errors();
        $writer = null;
        try {
            if (!$routed) {
                // Other wpdb implementations do not share the drop-in routing API.
                $database = $previous instanceof mysqli ? self::writableDatabase($previous) : null;
                return $previous instanceof mysqli && $database !== null ? new self($previous, $database) : null;
            }

            $connection = null;
            $database = null;
            foreach ($tables as $table) {
                $query = $db->prepare('UPDATE %i SET id = id WHERE 1 = 0', $table);
                $handle = self::routeWrite($db, $query);
                if (!$handle instanceof mysqli || ($connection !== null && $handle !== $connection)) {
                    return null;
                }
                $selected = self::writableDatabase($handle);
                if ($selected === null || ($database !== null && $selected !== $database)) {
                    return null;
                }
                $connection = $handle;
                $database = $selected;
            }

            $writer = new self($connection, $database);
            return $writer;
        } catch (mysqli_sql_exception | Error) {
            return null;
        } finally {
            $db->show_errors($showErrors);
            if ($routed) {
                // A router can return a cached handle without updating wpdb.
                $db->__set('dbh', $writer->handle ?? $previous);
            }
        }
    }

    public static function routesQueries(wpdb $db): bool
    {
        return is_a($db, 'HyperDB') || is_a($db, 'LudicrousDB');
    }

    /**
     * Run a read through a supported router's primary connection. Preserve
     * the original handle in case the caller owns a native transaction.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function withPrimaryReads(wpdb $db, callable $operation): mixed
    {
        if (!self::routesQueries($db)) {
            return $operation();
        }

        // LudicrousDB retains srtm as an alias for its primary read setting.
        $previous = $db->__get('srtm');
        $handle = $db->__get('dbh');
        $db->__set('srtm', true);
        try {
            return $operation();
        } finally {
            $db->__set('srtm', $previous);
            $db->__set('dbh', $handle);
        }
    }

    public static function writableDatabase(mysqli $connection): ?string
    {
        $result = $connection->query(self::WRITABLE_SQL);
        if (!$result instanceof mysqli_result) {
            return null;
        }

        try {
            $row = $result->fetch_row();
            return is_string($row[0] ?? null) && $row[0] !== '' && (string) ($row[1] ?? '') === '1' ? $row[0] : null;
        } finally {
            $result->free();
        }
    }

    private static function routeWrite(wpdb $db, string $query): mixed
    {
        // The known routers accept SQL here, unlike the default wpdb driver.
        // Newer LudicrousDB releases accept an explicit non-bailing argument.
        $connect = new ReflectionMethod($db, 'db_connect');
        if (is_a($db, 'LudicrousDB') && $connect->getNumberOfParameters() >= 2) {
            return $connect->invoke($db, false, $query);
        }
        return $connect->invoke($db, $query);
    }
}
