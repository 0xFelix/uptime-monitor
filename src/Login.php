<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

/** Password check with per-IP lockout against brute force. */
final class Login
{
    public const MAX_ATTEMPTS = 5;
    public const LOCK_SECONDS = 900;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $db,
        private readonly Clock $clock,
    ) {
    }

    /** @return 'ok'|'invalid'|'locked' */
    public function attempt(string $ip, string $username, string $password): string
    {
        $now = $this->clock->now();
        if ($this->locked($this->row($ip), $now)) {
            return 'locked';
        }
        // The slow password check runs before taking the write lock, so it does
        // not hold up heartbeats. An unknown username is checked against another
        // user's hash, so timing does not reveal which usernames exist.
        $users = $this->config->users;
        $ok = password_verify($password, $users[$username] ?? reset($users))
            && isset($users[$username]);
        return Database::transaction($this->db, function () use ($ip, $ok, $now): string {
            // Read again under the lock: a parallel attempt may have locked meanwhile.
            $row = $this->row($ip);
            if ($this->locked($row, $now)) {
                return 'locked';
            }
            if ($ok) {
                $this->db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
                return 'ok';
            }
            // Failures older than the lock period are forgotten.
            $attempts = ($now - (int) $row['last_attempt'] < self::LOCK_SECONDS ? (int) $row['attempts'] : 0) + 1;
            $locked = $attempts >= self::MAX_ATTEMPTS ? $now + self::LOCK_SECONDS : null;
            $this->db->prepare(
                'INSERT INTO login_attempts (ip, attempts, last_attempt, locked_until) VALUES (?, ?, ?, ?)
                 ON CONFLICT(ip) DO UPDATE SET attempts = excluded.attempts, last_attempt = excluded.last_attempt, locked_until = excluded.locked_until',
            )->execute([$ip, $locked === null ? $attempts : 0, $now, $locked]);
            return $locked === null ? 'invalid' : 'locked';
        });
    }

    /** @return array{attempts: int|string, last_attempt: int|string, locked_until: int|string|null} */
    private function row(string $ip): array
    {
        $st = $this->db->prepare('SELECT attempts, last_attempt, locked_until FROM login_attempts WHERE ip = ?');
        $st->execute([$ip]);
        return $st->fetch() ?: ['attempts' => 0, 'last_attempt' => 0, 'locked_until' => null];
    }

    /** @param array{locked_until: int|string|null} $row */
    private function locked(array $row, int $now): bool
    {
        return $row['locked_until'] !== null && (int) $row['locked_until'] > $now;
    }
}
