<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Support;

use UptimeMonitor\Clock;

final class FixedClock implements Clock
{
    public int $now = 0;

    public function now(): int
    {
        return $this->now;
    }

    /** Sets the time from a Europe/Berlin local time, e.g. '2026-03-30 08:30'. */
    public function at(string $local): void
    {
        $this->now = self::ts($local);
    }

    public static function ts(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    }

    public function advance(int $minutes): void
    {
        $this->now += $minutes * 60;
    }
}
