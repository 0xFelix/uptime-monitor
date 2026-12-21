<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UptimeMonitor\Format;

final class FormatTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function offsets(): iterable
    {
        yield 'winter' => ['Europe/Berlin', '2026-01-15 12:00', 'UTC+1'];
        yield 'summer' => ['Europe/Berlin', '2026-07-15 12:00', 'UTC+2'];
        yield 'half hour' => ['Asia/Kolkata', '2026-01-15 12:00', 'UTC+5:30'];
        yield 'negative' => ['America/New_York', '2026-01-15 12:00', 'UTC-5'];
        yield 'zero' => ['UTC', '2026-01-15 12:00', 'UTC'];
    }

    #[DataProvider('offsets')]
    public function testUtcOffset(string $zone, string $utc, string $expected): void
    {
        $ts = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
        self::assertSame($expected, Format::utcOffset($ts, new \DateTimeZone($zone)));
    }
}
