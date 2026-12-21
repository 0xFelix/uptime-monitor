<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

final class Database
{
    /** Schema migrations by version number; applied in order, tracked in PRAGMA user_version. */
    private const MIGRATIONS = [
        1 => [
            'CREATE TABLE host_state (
                host_id TEXT PRIMARY KEY,
                last_seen INTEGER,
                status TEXT NOT NULL,
                status_since INTEGER NOT NULL,
                alerted INTEGER NOT NULL DEFAULT 0,
                last_schedule_check INTEGER
            )',
            'CREATE TABLE events (
                id INTEGER PRIMARY KEY,
                host_id TEXT NOT NULL,
                type TEXT NOT NULL,
                at INTEGER NOT NULL
            )',
            'CREATE INDEX events_host_at ON events (host_id, at)',
            'CREATE INDEX events_at ON events (at)',
            'CREATE TABLE login_attempts (
                ip TEXT PRIMARY KEY,
                attempts INTEGER NOT NULL,
                last_attempt INTEGER NOT NULL,
                locked_until INTEGER
            )',
            'CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)',
        ],
    ];

    public static function open(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 30000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // Check without a lock first, so ordinary requests never wait for the write lock.
        if (self::version($pdo) < array_key_last(self::MIGRATIONS)) {
            self::transaction($pdo, function () use ($pdo): void {
                $version = self::version($pdo);
                foreach (self::MIGRATIONS as $v => $statements) {
                    if ($v > $version) {
                        foreach ($statements as $sql) {
                            $pdo->exec($sql);
                        }
                        $pdo->exec("PRAGMA user_version = $v");
                    }
                }
            });
        }
        return $pdo;
    }

    private static function version(PDO $pdo): int
    {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    }

    /**
     * Runs $fn in a write transaction (BEGIN IMMEDIATE, so concurrent pings and
     * cron runs serialize instead of failing on lock upgrades).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function transaction(PDO $pdo, callable $fn): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
