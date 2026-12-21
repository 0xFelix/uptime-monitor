<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

/**
 * Alerting logic: records heartbeats and decides about state changes and mails.
 *
 * All modes track online/offline the same way (up/down events), so runs of
 * scheduled and manual hosts can be shown too. Only 'always' hosts alert on
 * going offline; 'scheduled' hosts alert when a slot passes without a heartbeat.
 *
 * Mails are queued while a host is evaluated. The cron run sends them inside
 * the host's transaction, so a failed alert rolls back and is retried on the
 * next run. A ping sends them after its commit: a heartbeat is never lost to
 * a mail failure; such a mail is only logged.
 */
final class Monitor
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $db,
        private readonly Clock $clock,
        private readonly Mailer $mailer,
    ) {
    }

    /** @var list<array{string, string}> subject and body of mails queued by evaluate() */
    private array $outbox = [];

    public function ping(string $hostId): void
    {
        $this->outbox = [];
        Database::transaction($this->db, function () use ($hostId): void {
            $now = $this->clock->now();
            // Catch up first, in case the cron run that should have seen an outage did not happen yet.
            $s = $this->evaluate($hostId, $now);
            if ($s['status'] !== 'online') {
                $this->event($hostId, 'up', $now);
                if ($s['alerted']) {
                    $this->mailRecovery($hostId, $s, $now);
                }
                $s['status'] = 'online';
                $s['status_since'] = $now;
                $s['alerted'] = 0;
            }
            $s['last_seen'] = $now;
            $this->save($s);
        });
        foreach ($this->outbox as [$subject, $body]) {
            try {
                $this->mailer->send($subject, $body);
            } catch (\Throwable $e) {
                error_log("uptime-monitor: mail '$subject' failed: " . $e->getMessage());
            }
        }
    }

    /** Cron entry point. Evaluates every host; a failure on one host does not stop the others. */
    public function check(): void
    {
        $errors = [];
        foreach (array_keys($this->config->hosts) as $hostId) {
            try {
                Database::transaction($this->db, function () use ($hostId): void {
                    $this->outbox = [];
                    $this->save($this->evaluate($hostId, $this->clock->now()));
                    foreach ($this->outbox as [$subject, $body]) {
                        $this->mailer->send($subject, $body);
                    }
                });
            } catch (\Throwable $e) {
                $errors[] = "check of host $hostId failed: " . $e->getMessage();
            }
        }
        if ($errors !== []) {
            throw new \RuntimeException(implode("\n", $errors));
        }
    }

    /**
     * Deletes events and login attempts past the retention period. Keeps each
     * host's newest up/down event, which still defines its current state.
     */
    public function purge(): void
    {
        $now = $this->clock->now();
        $this->db->prepare("DELETE FROM events WHERE at < ? AND id NOT IN
            (SELECT MAX(id) FROM events WHERE type IN ('up', 'down') GROUP BY host_id)")
            ->execute([$now - $this->config->retentionDays * 86400]);
        $this->db->prepare('DELETE FROM login_attempts WHERE last_attempt < ? AND (locked_until IS NULL OR locked_until < ?)')
            ->execute([$now - 86400, $now]);
    }

    /**
     * @return array{host_id: string, last_seen: ?int, status: string, status_since: int, alerted: int, last_schedule_check: int}
     */
    public function state(string $hostId): array
    {
        $st = $this->db->prepare('SELECT * FROM host_state WHERE host_id = ?');
        $st->execute([$hostId]);
        $row = $st->fetch();
        if ($row === false) {
            // Unknown until the first heartbeat. Schedule checks start now, so a
            // newly added host is not alerted for slots before it existed.
            $now = $this->clock->now();
            return ['host_id' => $hostId, 'last_seen' => null, 'status' => 'unknown', 'status_since' => $now, 'alerted' => 0, 'last_schedule_check' => $now];
        }
        return [
            'host_id' => $hostId,
            'last_seen' => $row['last_seen'] === null ? null : (int) $row['last_seen'],
            'status' => (string) $row['status'],
            'status_since' => (int) $row['status_since'],
            'alerted' => (int) $row['alerted'],
            'last_schedule_check' => (int) $row['last_schedule_check'],
        ];
    }

    /**
     * Applies time-based transitions (offline detection, missed schedule slots) for one host.
     *
     * @return array{host_id: string, last_seen: ?int, status: string, status_since: int, alerted: int, last_schedule_check: int}
     */
    private function evaluate(string $hostId, int $now): array
    {
        $host = $this->config->hosts[$hostId];
        $s = $this->state($hostId);
        $grace = $this->config->offlineAfter;

        if ($s['status'] === 'online' && $s['last_seen'] !== null && $now - $s['last_seen'] >= $grace) {
            // The outage starts at the last heartbeat, not at detection time.
            $s['status'] = 'offline';
            $s['status_since'] = $s['last_seen'];
            $this->event($hostId, 'down', $s['last_seen']);
            if ($host['mode'] === 'always') {
                $this->outbox[] = [
                    "[{$this->config->title}] {$host['name']} offline",
                    "{$host['name']} is offline.\n\n"
                    . 'Last seen: ' . $this->time($s['last_seen']) . "\n"
                    . 'Detected:  ' . $this->time($now) . "\n\n"
                    . 'No heartbeat for ' . Format::duration($now - $s['last_seen']) . ".\n",
                ];
                $s['alerted'] = 1;
            }
        }

        if ($host['mode'] === 'scheduled') {
            $slot = Schedule::latestDue($host['schedule'], $this->config->timezone, $now, $grace);
            if ($slot !== null && $slot > $s['last_schedule_check']) {
                // Any heartbeat since the slot start means the run happened (even if
                // it started early or this check runs late).
                if ($s['last_seen'] === null || $s['last_seen'] < $slot) {
                    $this->event($hostId, 'schedule_missed', $slot);
                    $this->outbox[] = [
                        "[{$this->config->title}] {$host['name']} did not start",
                        "{$host['name']} did not start.\n\n"
                        . 'Scheduled: ' . $this->time($slot) . "\n"
                        . 'No heartbeat by ' . $this->time($slot + $grace) . ".\n"
                        . 'Last seen: ' . ($s['last_seen'] === null ? 'never' : $this->time($s['last_seen'])) . "\n",
                    ];
                    $s['alerted'] = 1;
                }
                $s['last_schedule_check'] = $slot;
            }
        }

        return $s;
    }

    /** @param array{status_since: int, last_schedule_check: int} $s */
    private function mailRecovery(string $hostId, array $s, int $now): void
    {
        $host = $this->config->hosts[$hostId];
        if ($host['mode'] === 'scheduled') {
            $slot = $s['last_schedule_check'];
            $late = Format::duration($now - $slot);
            $this->outbox[] = [
                "[{$this->config->title}] {$host['name']} started ($late late)",
                "{$host['name']} started late.\n\n"
                . 'Scheduled: ' . $this->time($slot) . "\n"
                . 'Started:   ' . $this->time($now) . "\n",
            ];
            return;
        }
        $down = Format::duration($now - $s['status_since']);
        $this->outbox[] = [
            "[{$this->config->title}] {$host['name']} back online (down $down)",
            "{$host['name']} is back online.\n\n"
            . 'Offline since: ' . $this->time($s['status_since']) . " (last seen)\n"
            . 'Back online:   ' . $this->time($now) . "\n"
            . "Duration:      $down\n",
        ];
    }

    private function event(string $hostId, string $type, int $at): void
    {
        $this->db->prepare('INSERT INTO events (host_id, type, at) VALUES (?, ?, ?)')->execute([$hostId, $type, $at]);
    }

    /** @param array{host_id: string, last_seen: ?int, status: string, status_since: int, alerted: int, last_schedule_check: int} $s */
    private function save(array $s): void
    {
        $this->db->prepare(
            'INSERT INTO host_state (host_id, last_seen, status, status_since, alerted, last_schedule_check)
             VALUES (:host_id, :last_seen, :status, :status_since, :alerted, :last_schedule_check)
             ON CONFLICT(host_id) DO UPDATE SET last_seen = excluded.last_seen, status = excluded.status,
                status_since = excluded.status_since, alerted = excluded.alerted,
                last_schedule_check = excluded.last_schedule_check',
        )->execute($s);
    }

    private function time(int $ts): string
    {
        return Format::dateTime($ts, $this->config->timezone) . ' (' . $this->config->timezone->getName() . ')';
    }
}
