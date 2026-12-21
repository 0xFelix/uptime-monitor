<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use UptimeMonitor\Format;
use UptimeMonitor\Tests\Support\TestCase;
use UptimeMonitor\WeeklyReport;

final class WeeklyReportTest extends TestCase
{
    public function testReportIsSentOncePerWeek(): void
    {
        $report = new WeeklyReport($this->config, $this->db, $this->clock, $this->history, $this->mailer);
        $this->clock->at('2026-12-16 12:00'); // Wednesday, fresh install: sends right away
        self::assertTrue($report->sendIfDue());
        $this->clock->at('2026-12-21 10:59');
        self::assertFalse($report->sendIfDue());
        $this->clock->at('2026-12-21 11:00');
        self::assertTrue($report->sendIfDue());
        $this->clock->at('2026-12-21 11:01');
        self::assertFalse($report->sendIfDue());
        self::assertSame(['[Uptime Monitor] Weekly report, week 51', '[Uptime Monitor] Weekly report, week 52'], $this->mailer->subjects());
    }

    public function testReportContent(): void
    {
        $this->clock->at('2026-12-14 12:00');
        $this->online('main', 1);
        $this->online('manual', 61); // Mon 12:01 - 13:01
        $this->clock->at('2026-12-21 08:30');
        $this->online('weekly', 121);
        $this->clock->at('2026-12-21 11:00');
        $this->monitor->check(); // main went offline at Mon 12:00 last week

        [$subject, $body] = (new WeeklyReport($this->config, $this->db, $this->clock, $this->history, $this->mailer))->build();
        self::assertSame('[Uptime Monitor] Weekly report, week 52', $subject);
        self::assertStringContainsString('- Main: 0.00% uptime, 1 outage', $body);
        self::assertStringContainsString('Mon 2026-12-14 12:00 - ongoing (6 d 23 h)', $body);
        self::assertStringContainsString('- Weekly: ran Mon 2026-12-21 08:30 - 10:30 (2 h)', $body);
        self::assertStringContainsString('- Manual: last run Mon 2026-12-14 12:01 - 13:01 (1 h)', $body);
    }

    public function testFormat(): void
    {
        self::assertSame('< 1 min', Format::duration(59));
        self::assertSame('45 min', Format::duration(45 * 60));
        self::assertSame('1 h 12 min', Format::duration(72 * 60));
        self::assertSame('2 h', Format::duration(7200));
        self::assertSame('3 d 2 h', Format::duration(3 * 86400 + 7200 + 600));
        self::assertSame('100%', Format::percent(100.0));
        self::assertSame('99.99%', Format::percent(99.999));
    }
}
