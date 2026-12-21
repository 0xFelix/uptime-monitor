<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

/**
 * Read side: outages, runs, uptime and daily bars, all derived from events.
 *
 * An outage is a 'down' event up to the next 'up' (or now, if ongoing); a run is
 * an 'up' up to the next 'down'. Events are only kept for the retention period,
 * so a pair cut in half by the purge is dropped or treated as starting at the
 * first remaining event.
 */
final class History
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $db,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<array{start: int, end: ?int}> end is null while ongoing */
    public function outages(string $hostId): array
    {
        return $this->intervals($hostId, 'down', 'up');
    }

    /** @return list<array{start: int, end: ?int}> end is null while running */
    public function runs(string $hostId): array
    {
        return $this->intervals($hostId, 'up', 'down');
    }

    /** @return list<int> slot start times of missed scheduled runs */
    public function missedSlots(string $hostId): array
    {
        $st = $this->db->prepare("SELECT at FROM events WHERE host_id = ? AND type = 'schedule_missed' ORDER BY at");
        $st->execute([$hostId]);
        return array_values(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Time of the oldest stored event, i.e. since when data exists. */
    private function firstEvent(string $hostId): ?int
    {
        $st = $this->db->prepare('SELECT MIN(at) FROM events WHERE host_id = ?');
        $st->execute([$hostId]);
        $v = $st->fetchColumn();
        return $v === null || $v === false ? null : (int) $v;
    }

    /**
     * Uptime in percent over [$from, $to], counted only from the first stored
     * event on (time before a host was ever seen is not downtime). Null without data.
     */
    public function uptime(string $hostId, int $from, int $to): ?float
    {
        $first = $this->firstEvent($hostId);
        if ($first === null) {
            return null;
        }
        $from = max($from, $first);
        if ($from >= $to) {
            return null;
        }
        $down = 0;
        foreach ($this->outages($hostId) as $o) {
            $down += self::overlap($o['start'], $o['end'] ?? $this->clock->now(), $from, $to);
        }
        return 100.0 * (1 - $down / ($to - $from));
    }

    /**
     * One entry per local calendar day, oldest first, the last one being today.
     * state: 'up' (no outage), 'down' (any outage that day), 'ran' (scheduled or
     * manual host was online), 'missed' (scheduled run missed), 'none' (no data
     * or expected offline).
     *
     * @return list<array{date: string, state: string, details: list<string>}>
     */
    public function days(string $hostId, int $count): array
    {
        $tz = $this->config->timezone;
        $now = $this->clock->now();
        $mode = $this->config->hosts[$hostId]['mode'];
        $first = $this->firstEvent($hostId);
        $outages = $mode === 'always' ? $this->outages($hostId) : [];
        $runs = $mode === 'always' ? [] : $this->runs($hostId);
        $missed = $this->missedSlots($hostId);

        $today = Format::local($now, $tz)->setTime(0, 0);
        $out = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $day = $today->modify("-$i days");
            // Days are local midnight to midnight, so 23 or 25 h long around DST changes.
            $start = $day->getTimestamp();
            $end = min($day->modify('+1 day')->getTimestamp(), $now);
            $state = 'none';
            $details = [];

            if ($mode === 'always') {
                if ($first !== null && $first < $end) {
                    $down = 0;
                    foreach ($outages as $o) {
                        $oEnd = $o['end'] ?? $now;
                        $d = self::overlap($o['start'], $oEnd, $start, $end);
                        if ($d > 0 || ($o['start'] >= $start && $o['start'] < $end)) {
                            $down += $d;
                            $details[] = 'Down ' . $this->span($o['start'], $o['end'])
                                . ' (' . Format::duration($oEnd - $o['start']) . ')';
                        }
                    }
                    $state = $details === [] ? 'up' : 'down';
                    if ($state === 'up') {
                        $details[] = 'No downtime';
                    } else {
                        array_unshift($details, 'Downtime this day: ' . Format::duration($down));
                    }
                } else {
                    $details[] = 'No data';
                }
            } else {
                foreach ($missed as $m) {
                    if ($m >= $start && $m < $end) {
                        $state = 'missed';
                        $details[] = 'Missed run scheduled for ' . Format::local($m, $tz)->format('H:i');
                    }
                }
                foreach ($runs as $r) {
                    $rEnd = $r['end'] ?? $now;
                    if (self::overlap($r['start'], $rEnd, $start, $end) > 0 || ($r['start'] >= $start && $r['start'] < $end)) {
                        $state = $state === 'missed' ? 'missed' : 'ran';
                        $details[] = 'Ran ' . $this->span($r['start'], $r['end'])
                            . ' (' . Format::duration($rEnd - $r['start']) . ')';
                    }
                }
                if ($details === []) {
                    $details[] = 'Did not run';
                }
            }
            $out[] = ['date' => $day->format('D Y-m-d'), 'state' => $state, 'details' => $details];
        }
        return $out;
    }

    /** @return list<array{start: int, end: ?int}> */
    private function intervals(string $hostId, string $open, string $close): array
    {
        $st = $this->db->prepare("SELECT type, at FROM events WHERE host_id = ? AND type IN ('up', 'down') ORDER BY at, id");
        $st->execute([$hostId]);
        $out = [];
        $start = null;
        foreach ($st->fetchAll() as $e) {
            if ($e['type'] === $open && $start === null) {
                $start = (int) $e['at'];
            } elseif ($e['type'] === $close && $start !== null) {
                $out[] = ['start' => $start, 'end' => (int) $e['at']];
                $start = null;
            }
        }
        if ($start !== null) {
            $out[] = ['start' => $start, 'end' => null];
        }
        return $out;
    }

    /** "HH:MM - HH:MM", with dates where the interval leaves the start day. */
    public function span(int $start, ?int $end): string
    {
        $tz = $this->config->timezone;
        if ($end === null) {
            return Format::dateTime($start, $tz) . ' - ongoing';
        }
        $sameDay = Format::local($start, $tz)->format('Ymd') === Format::local($end, $tz)->format('Ymd');
        return Format::dateTime($start, $tz) . ' - ' . ($sameDay ? Format::local($end, $tz)->format('H:i') : Format::dateTime($end, $tz));
    }

    private static function overlap(int $a1, int $a2, int $b1, int $b2): int
    {
        return max(0, min($a2, $b2) - max($a1, $b1));
    }
}
