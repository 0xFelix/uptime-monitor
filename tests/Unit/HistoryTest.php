<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use UptimeMonitor\Tests\Support\FixedClock;
use UptimeMonitor\Tests\Support\TestCase;

final class HistoryTest extends TestCase
{
    private function event(string $host, string $type, string $local): void
    {
        $this->db->prepare('INSERT INTO events (host_id, type, at) VALUES (?, ?, ?)')->execute([$host, $type, FixedClock::ts($local)]);
    }

    public function testUptimeAndBarsWithOutageSpanningMidnightAndDays(): void
    {
        $this->event('main', 'up', '2026-06-01 00:00');
        $this->event('main', 'down', '2026-06-05 23:00');
        $this->event('main', 'up', '2026-06-07 01:00'); // 26 h outage
        $this->clock->at('2026-06-11 00:00');

        $uptime = $this->history->uptime('main', FixedClock::ts('2026-06-01 00:00'), $this->clock->now);
        self::assertEqualsWithDelta(100 * (1 - 26 / 240), $uptime, 1e-9);

        $days = $this->history->days('main', 12);
        self::assertSame(['none', 'up', 'up', 'up', 'up', 'down', 'down', 'down', 'up', 'up', 'up', 'up'], array_column($days, 'state'));
        self::assertSame('Sun 2026-05-31', $days[0]['date']);
        self::assertSame('Downtime this day: 1 h', $days[5]['details'][0]);
        self::assertSame('Downtime this day: 1 d', $days[6]['details'][0]);
        self::assertSame('Down Fri 2026-06-05 23:00 - Sun 2026-06-07 01:00 (1 d 2 h)', $days[6]['details'][1]);
        self::assertSame('Thu 2026-06-11', $days[11]['date']);
    }

    public function testOngoingOutageCountsUntilNow(): void
    {
        $this->event('main', 'up', '2026-06-10 00:00');
        $this->event('main', 'down', '2026-06-10 18:00');
        $this->clock->at('2026-06-11 00:00');
        self::assertEqualsWithDelta(75.0, $this->history->uptime('main', FixedClock::ts('2026-06-10 00:00'), $this->clock->now), 1e-9);
        self::assertSame([['start' => FixedClock::ts('2026-06-10 18:00'), 'end' => null]], $this->history->outages('main'));
    }

    public function testUptimeIgnoresTimeBeforeFirstEvent(): void
    {
        $this->event('main', 'up', '2026-06-10 12:00');
        $this->clock->at('2026-06-11 00:00');
        self::assertSame(100.0, $this->history->uptime('main', FixedClock::ts('2026-03-01 00:00'), $this->clock->now));
        self::assertNull($this->history->uptime('offsite-unknown', 0, $this->clock->now));
    }

    public function testDaysAroundDstAreLocalCalendarDays(): void
    {
        $this->event('main', 'up', '2026-03-28 00:00');
        $this->event('main', 'down', '2026-03-29 23:30');
        $this->event('main', 'up', '2026-03-30 00:30');
        $this->clock->at('2026-03-30 12:00');
        $days = $this->history->days('main', 3);
        self::assertSame(['Sat 2026-03-28', 'Sun 2026-03-29', 'Mon 2026-03-30'], array_column($days, 'date'));
        self::assertSame(['up', 'down', 'down'], array_column($days, 'state'));
        self::assertSame('Downtime this day: 30 min', $days[1]['details'][0]);
    }

    public function testScheduledBarsShowRunsAndMissedSlots(): void
    {
        $this->event('weekly', 'up', '2026-06-01 08:30');
        $this->event('weekly', 'down', '2026-06-01 10:30');
        $this->event('weekly', 'schedule_missed', '2026-06-08 08:30');
        $this->clock->at('2026-06-09 12:00');
        $days = $this->history->days('weekly', 9);
        self::assertSame('ran', $days[0]['state']);
        self::assertSame('Ran Mon 2026-06-01 08:30 - 10:30 (2 h)', $days[0]['details'][0]);
        self::assertSame('none', $days[1]['state']);
        self::assertSame('missed', $days[7]['state']);
    }
}
