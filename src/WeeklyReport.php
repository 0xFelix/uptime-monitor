<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

/** Weekly summary mail; doubles as a heartbeat of the monitor itself. */
final class WeeklyReport
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $db,
        private readonly Clock $clock,
        private readonly History $history,
        private readonly Mailer $mailer,
    ) {
    }

    /**
     * Sends the report once per configured slot (a fresh install sends the
     * latest one right away). Called from the check cron job.
     */
    public function sendIfDue(): bool
    {
        return Database::transaction($this->db, function (): bool {
            $due = Schedule::latestDue($this->config->weeklyReport, $this->config->timezone, $this->clock->now(), 0);
            $last = $this->db->query("SELECT value FROM meta WHERE key = 'last_weekly_report'")->fetchColumn();
            if ($due === null || ($last !== false && $due <= (int) $last)) {
                return false;
            }
            [$subject, $body] = $this->build();
            $this->mailer->send($subject, $body);
            $this->db->prepare("INSERT INTO meta (key, value) VALUES ('last_weekly_report', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")
                ->execute([$due]);
            return true;
        });
    }

    /** @return array{string, string} subject and body */
    public function build(): array
    {
        $tz = $this->config->timezone;
        $now = $this->clock->now();
        $from = $now - 7 * 86400;
        $week = (int) Format::local($now, $tz)->format('W');
        $lines = ['Period: ' . Format::dateTime($from, $tz) . ' - ' . Format::dateTime($now, $tz) . ' (' . $tz->getName() . ')'];

        foreach (['always' => 'Always-on hosts', 'scheduled' => 'Scheduled hosts', 'manual' => 'Manual hosts'] as $mode => $title) {
            $hosts = array_filter($this->config->hosts, fn ($h) => $h['mode'] === $mode);
            if ($hosts === []) {
                continue;
            }
            $lines[] = '';
            $lines[] = $title;
            foreach ($hosts as $id => $h) {
                $lines = [...$lines, ...match ($mode) {
                    'always' => $this->always($id, $h['name'], $from, $now),
                    'scheduled' => $this->scheduled($id, $h['name'], $from, $now),
                    default => $this->manual($id, $h['name']),
                }];
            }
        }

        return ["[{$this->config->title}] Weekly report, week $week", implode("\n", $lines) . "\n"];
    }

    /** @return list<string> */
    private function always(string $id, string $name, int $from, int $now): array
    {
        $uptime = $this->history->uptime($id, $from, $now);
        if ($uptime === null) {
            return ["- $name: no data"];
        }
        $outages = array_values(array_filter($this->history->outages($id), fn ($o) => ($o['end'] ?? $now) > $from));
        $n = count($outages);
        $out = ["- $name: " . Format::percent($uptime) . ' uptime, ' . ($n === 0 ? 'no outages' : "$n outage" . ($n > 1 ? 's' : ''))];
        foreach ($outages as $o) {
            $out[] = '    ' . $this->history->span($o['start'], $o['end']) . ' (' . Format::duration(($o['end'] ?? $now) - $o['start']) . ')';
        }
        return $out;
    }

    /** @return list<string> */
    private function scheduled(string $id, string $name, int $from, int $now): array
    {
        $out = [];
        foreach ($this->history->missedSlots($id) as $m) {
            if ($m >= $from) {
                $out[] = "- $name: missed run scheduled for " . Format::dateTime($m, $this->config->timezone);
            }
        }
        foreach ($this->history->runs($id) as $r) {
            if (($r['end'] ?? $now) > $from) {
                $out[] = "- $name: ran " . $this->history->span($r['start'], $r['end']) . ' (' . Format::duration(($r['end'] ?? $now) - $r['start']) . ')';
            }
        }
        return $out === [] ? ["- $name: did not run"] : $out;
    }

    /** @return list<string> */
    private function manual(string $id, string $name): array
    {
        $runs = $this->history->runs($id);
        $last = end($runs);
        if ($last === false) {
            return ["- $name: no run on record"];
        }
        $dur = Format::duration(($last['end'] ?? $this->clock->now()) - $last['start']);
        return ["- $name: last run " . $this->history->span($last['start'], $last['end']) . " ($dur)"];
    }
}
