<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use UptimeMonitor\Tests\Support\TestCase;

final class MonitorTest extends TestCase
{
    public function testAlwaysHostGoesOfflineAfterExactly20MinutesAndRecoversOnce(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->online('main', 10); // last ping 10:09
        $this->idle(18); // 10:28
        self::assertSame([], $this->mailer->sent);
        self::assertSame('online', $this->monitor->state('main')['status']);

        $this->idle(1); // 10:29, 20 min after the last ping
        self::assertSame(['[Uptime Monitor] Main offline'], $this->mailer->subjects());
        $state = $this->monitor->state('main');
        self::assertSame('offline', $state['status']);
        self::assertSame($this->clock->now - 20 * 60, $state['status_since'], 'outage starts at last ping');

        $this->idle(60); // repeated checks, no duplicates
        self::assertCount(1, $this->mailer->sent);

        $this->monitor->ping('main'); // 11:29, 1 h 20 min after the last ping
        $this->monitor->ping('main');
        self::assertSame(['[Uptime Monitor] Main offline', '[Uptime Monitor] Main back online (down 1 h 20 min)'], $this->mailer->subjects());
        self::assertStringContainsString('Wed 2026-06-10 10:09', $this->mailer->body(1));
    }

    public function testPingAfterMissedCronRunsRecordsOutageWithAlertAndRecovery(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->monitor->ping('main');
        $this->clock->advance(45); // no cron runs in between
        $this->monitor->ping('main');
        self::assertSame(['[Uptime Monitor] Main offline', '[Uptime Monitor] Main back online (down 45 min)'], $this->mailer->subjects());
        self::assertCount(1, $this->history->outages('main'));
    }

    public function testMailFailureRollsBackAndRetries(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->online('main', 1);
        $this->mailer->fail = true;
        $log = ini_set('error_log', '/dev/null');
        $this->clock->advance(25);
        try {
            $this->monitor->check();
            self::fail('expected exception');
        } catch (\RuntimeException) {
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame('online', $this->monitor->state('main')['status']);

        $this->mailer->fail = false;
        $this->idle(1);
        self::assertSame(['[Uptime Monitor] Main offline'], $this->mailer->subjects());
        self::assertCount(1, $this->history->outages('main'));
    }

    public function testPingIsRecordedWhenRecoveryMailFails(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->online('main', 1);
        $this->idle(30);
        $this->mailer->fail = true;
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->monitor->ping('main');
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame('online', $this->monitor->state('main')['status']);
        self::assertSame(['[Uptime Monitor] Main offline'], $this->mailer->subjects());
    }

    public function testNeverSeenHostDoesNotAlert(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->idle(120);
        self::assertSame([], $this->mailer->sent);
        self::assertSame('unknown', $this->monitor->state('main')['status']);
    }

    public function testScheduledHostNormalRunDoesNotAlert(): void
    {
        $this->clock->at('2026-06-07 12:00'); // Sunday, host known
        $this->idle(1);
        $this->clock->at('2026-06-08 08:31'); // Monday
        $this->online('weekly', 120);
        $this->idle(24 * 60);
        self::assertSame([], $this->mailer->sent);
        self::assertSame('offline', $this->monitor->state('weekly')['status']);
        self::assertCount(1, $this->history->runs('weekly'));
    }

    public function testScheduledHostMissedSlotAlertsOnceAndLateStartRecovers(): void
    {
        $this->clock->at('2026-06-07 12:00');
        $this->idle(1);
        $this->clock->at('2026-06-08 08:40');
        $this->idle(9); // 08:49
        self::assertSame([], $this->mailer->sent);
        $this->idle(1); // 08:50
        self::assertSame(['[Uptime Monitor] Weekly did not start'], $this->mailer->subjects());
        $this->idle(30);
        self::assertCount(1, $this->mailer->sent, 'once per slot');

        $this->clock->at('2026-06-08 09:45');
        $this->monitor->ping('weekly');
        self::assertSame('[Uptime Monitor] Weekly started (1 h 15 min late)', $this->mailer->subjects()[1]);
        $this->online('weekly', 5);
        self::assertCount(2, $this->mailer->sent);
    }

    public function testScheduledHostStartedEarlyCountsAsRun(): void
    {
        $this->clock->at('2026-06-07 12:00');
        $this->idle(1);
        $this->clock->at('2026-06-08 08:20');
        $this->online('weekly', 40);
        self::assertSame([], $this->mailer->sent);
    }

    public function testScheduledHostAddedAfterSlotIsNotAlertedForIt(): void
    {
        $this->clock->at('2026-06-08 10:00'); // Monday, after the slot; first run ever
        $this->idle(5);
        self::assertSame([], $this->mailer->sent);
    }

    public function testScheduledHostOfflineOutsideWindowIsNeutral(): void
    {
        $this->clock->at('2026-06-09 10:00'); // Tuesday
        $this->online('weekly', 10);
        $this->idle(3 * 24 * 60);
        self::assertSame([], $this->mailer->sent);
    }

    /** @return iterable<string, array{string, string}> */
    public static function dstMondays(): iterable
    {
        // Summer time starts Sun 2026-03-29, ends Sun 2026-10-25.
        yield 'before spring change' => ['2026-03-23', '+01:00'];
        yield 'after spring change' => ['2026-03-30', '+02:00'];
        yield 'before autumn change' => ['2026-10-19', '+02:00'];
        yield 'after autumn change' => ['2026-10-26', '+01:00'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dstMondays')]
    public function testScheduleUsesLocalTimeAcrossDst(string $monday, string $offset): void
    {
        $slot = (new \DateTimeImmutable("{$monday}T08:30:00$offset"))->getTimestamp();

        $this->clock->now = $slot - 3 * 86400;
        $this->idle(1);
        $this->clock->now = $slot + 19 * 60;
        $this->monitor->check();
        self::assertSame([], $this->mailer->sent);
        $this->clock->now = $slot + 20 * 60;
        $this->monitor->check();
        self::assertSame(['[Uptime Monitor] Weekly did not start'], $this->mailer->subjects());
        self::assertStringContainsString("Mon $monday 08:30 (Europe/Berlin)", $this->mailer->body(0));
        self::assertStringContainsString("Mon $monday 08:50 (Europe/Berlin)", $this->mailer->body(0));
    }

    public function testManualHostNeverAlerts(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $this->online('manual', 30);
        $this->idle(7 * 24 * 60);
        $this->online('manual', 5);
        self::assertSame([], array_filter($this->mailer->subjects(), fn ($s) => str_contains($s, 'Manual')));
        self::assertCount(2, $this->history->runs('manual'));
    }

    public function testPurgeDeletesEventsOlderThanRetention(): void
    {
        $this->clock->at('2025-06-01 10:00');
        $this->online('manual', 30);
        $this->idle(30);
        $this->clock->at('2026-06-01 10:00');
        $this->online('manual', 30);
        $count = fn () => (int) $this->db->query("SELECT COUNT(*) FROM events WHERE host_id = 'manual'")->fetchColumn();
        self::assertSame(3, $count());
        $this->monitor->purge();
        self::assertSame(1, $count(), 'only the new up event remains');
    }

    public function testPurgeKeepsStateOfHostWithoutOutage(): void
    {
        $this->clock->at('2025-06-01 10:00');
        $this->online('main', 5);
        // Jump without check() or ping(), as if the host had pinged all year.
        $this->clock->at('2026-06-10 10:00');
        $this->monitor->purge();
        $now = $this->clock->now();
        self::assertSame(100.0, $this->history->uptime('main', $now - 30 * 86400, $now));
    }
}
