<?php

declare(strict_types=1);

namespace UptimeMonitor;

/**
 * Validated configuration. Built only through load()/fromArray(), which reject
 * any invalid config as a whole, so the app never runs half-configured.
 */
final class Config
{
    private const MODES = ['always', 'scheduled', 'manual'];

    private const WEEKDAYS = [
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
        'friday' => 5, 'saturday' => 6, 'sunday' => 7,
    ];

    /**
     * @param array<string, mixed> $mail
     * @param non-empty-array<string, string> $users username => password hash
     * @param list<array{weekday: int, time: string}> $weeklyReport
     * @param array<string, array{name: string, mode: string, token_hash: string, schedule: list<array{weekday: int, time: string}>}> $hosts
     */
    private function __construct(
        public readonly \DateTimeZone $timezone,
        public readonly int $offlineAfter,
        public readonly int $retentionDays,
        public readonly array $mail,
        public readonly array $users,
        public readonly array $weeklyReport,
        public readonly array $hosts,
        public readonly string $database,
        public readonly string $title,
    ) {
    }

    public static function load(string $path, string $appRoot): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Config file not found: $path");
        }
        $raw = require $path;
        if (!is_array($raw)) {
            throw new \RuntimeException("Config file must return an array: $path");
        }
        return self::fromArray($raw, $appRoot);
    }

    /** @param array<mixed> $c */
    public static function fromArray(array $c, string $appRoot): self
    {
        $errors = [];

        $tz = null;
        try {
            $tz = new \DateTimeZone(is_string($c['timezone'] ?? null) ? $c['timezone'] : '');
        } catch (\Throwable) {
            $errors[] = 'timezone: must be a valid time zone identifier, e.g. Europe/Berlin';
        }

        $offline = self::positiveInt($c, 'offline_after_min', $errors);
        $retention = self::positiveInt($c, 'retention_days', $errors);

        $mail = is_array($c['mail'] ?? null) ? $c['mail'] : [];
        if (!isset($c['mail'])) {
            $errors[] = 'mail: missing';
        }
        foreach (['to', 'from'] as $k) {
            if (filter_var($mail[$k] ?? null, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = "mail.$k: must be an email address";
            }
        }
        $mail['transport'] ??= 'smtp';
        if ($mail['transport'] === 'smtp') {
            foreach (['smtp_host', 'smtp_user', 'smtp_pass'] as $k) {
                if (!is_string($mail[$k] ?? null) || $mail[$k] === '') {
                    $errors[] = "mail.$k: must be a non-empty string";
                }
            }
            if (!is_int($mail['smtp_port'] ?? null)) {
                $errors[] = 'mail.smtp_port: must be an integer';
            }
            if (!in_array($mail['smtp_secure'] ?? null, ['tls', 'ssl'], true)) {
                $errors[] = "mail.smtp_secure: must be 'tls' or 'ssl'";
            }
        } elseif ($mail['transport'] === 'file') {
            if (!is_string($mail['file'] ?? null) || $mail['file'] === '') {
                $errors[] = 'mail.file: must be a path';
            }
        } else {
            $errors[] = "mail.transport: must be 'smtp' or 'file'";
        }

        $users = [];
        if (!is_array($c['users'] ?? null) || $c['users'] === []) {
            $errors[] = 'users: must map at least one username to a password hash';
        } else {
            foreach ($c['users'] as $name => $hash) {
                if (!is_string($name) || $name === '') {
                    $errors[] = 'users: usernames must be non-empty strings';
                } elseif (!is_string($hash) || password_get_info($hash)['algoName'] === 'unknown') {
                    $errors[] = "users.$name: must be a password hash, see docs/setup.md";
                } else {
                    $users[$name] = $hash;
                }
            }
        }

        $weekly = self::slots([$c['weekly_report'] ?? null], 'weekly_report', $errors);

        $hosts = [];
        $seenHashes = [];
        if (!is_array($c['hosts'] ?? null) || $c['hosts'] === []) {
            $errors[] = 'hosts: must contain at least one host';
        } else {
            foreach ($c['hosts'] as $id => $h) {
                $p = "hosts.$id";
                if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
                    $errors[] = "$p: host id must be lowercase letters, digits, '-' or '_'";
                    continue;
                }
                if (!is_array($h)) {
                    $errors[] = "$p: must be an array";
                    continue;
                }
                if (!is_string($h['name'] ?? null) || $h['name'] === '') {
                    $errors[] = "$p.name: must be a non-empty string";
                }
                if (!in_array($h['mode'] ?? null, self::MODES, true)) {
                    $errors[] = "$p.mode: must be one of " . implode(', ', self::MODES);
                }
                $hash = $h['token_hash'] ?? null;
                if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
                    $errors[] = "$p.token_hash: must be a token hash, see docs/setup.md";
                } elseif (isset($seenHashes[$hash])) {
                    $errors[] = "$p.token_hash: same token as hosts.{$seenHashes[$hash]}";
                } else {
                    $seenHashes[$hash] = $id;
                }
                $schedule = [];
                if (($h['mode'] ?? null) === 'scheduled') {
                    if (!is_array($h['schedule'] ?? null) || $h['schedule'] === []) {
                        $errors[] = "$p.schedule: required for mode 'scheduled'";
                    } else {
                        $schedule = self::slots(array_values($h['schedule']), "$p.schedule", $errors);
                    }
                } elseif (isset($h['schedule'])) {
                    $errors[] = "$p.schedule: only allowed for mode 'scheduled'";
                }
                $hosts[$id] = [
                    'name' => (string) ($h['name'] ?? ''),
                    'mode' => (string) ($h['mode'] ?? ''),
                    'token_hash' => (string) $hash,
                    'schedule' => $schedule,
                ];
            }
        }

        $db = $c['database'] ?? 'data/monitor.sqlite';
        if (!is_string($db) || $db === '') {
            $errors[] = 'database: must be a path';
            $db = '';
        } elseif ($db[0] !== '/') {
            $db = $appRoot . '/' . $db;
        }

        $title = $c['title'] ?? 'Uptime Monitor';
        if (!is_string($title) || trim($title) === '' || preg_match('/[\x00-\x1f\x7f]/', $title) === 1) {
            $errors[] = 'title: must be a non-empty single-line string';
            $title = '';
        }

        if ($errors !== [] || $tz === null || $users === []) {
            throw new \RuntimeException("Invalid config:\n- " . implode("\n- ", $errors));
        }

        return new self($tz, $offline * 60, $retention, $mail, $users, $weekly, $hosts, $db, $title);
    }

    /** Id of the host owning $token, or null. Tokens are random, so a fast hash is enough. */
    public function hostForToken(string $token): ?string
    {
        $hash = hash('sha256', $token);
        $found = null;
        foreach ($this->hosts as $id => $h) {
            if (hash_equals($h['token_hash'], $hash)) {
                $found = $id;
            }
        }
        return $found;
    }

    /**
     * @param array<mixed> $c
     * @param list<string> $errors
     */
    private static function positiveInt(array $c, string $key, array &$errors): int
    {
        if (!is_int($c[$key] ?? null) || $c[$key] < 1) {
            $errors[] = "$key: must be a positive integer";
            return 1;
        }
        return $c[$key];
    }

    /**
     * @param list<mixed> $slots
     * @param list<string> $errors
     * @return list<array{weekday: int, time: string}>
     */
    private static function slots(array $slots, string $path, array &$errors): array
    {
        $out = [];
        foreach ($slots as $i => $s) {
            $p = "{$path}[$i]";
            $wd = is_array($s) && is_string($s['weekday'] ?? null) ? self::WEEKDAYS[strtolower($s['weekday'])] ?? null : null;
            $time = is_array($s) ? $s['time'] ?? null : null;
            if ($wd === null) {
                $errors[] = "$p.weekday: must be a weekday name, e.g. 'monday'";
            }
            if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $errors[] = "$p.time: must be HH:MM (24 h)";
            }
            if ($wd !== null && is_string($time)) {
                $out[] = ['weekday' => $wd, 'time' => $time];
            }
        }
        return $out;
    }
}
