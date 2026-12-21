<?php

declare(strict_types=1);

namespace UptimeMonitor;

final class Format
{
    /** "45 min", "1 h 12 min", "3 d 2 h" (minutes are dropped once days are shown). */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return '< 1 min';
        }
        $min = intdiv($seconds, 60);
        $d = intdiv($min, 1440);
        $h = intdiv($min % 1440, 60);
        $m = $min % 60;
        $parts = [];
        if ($d > 0) {
            $parts[] = "$d d";
        }
        if ($h > 0) {
            $parts[] = "$h h";
        }
        if ($d === 0 && $m > 0) {
            $parts[] = "$m min";
        }
        return implode(' ', $parts);
    }

    public static function dateTime(int $ts, \DateTimeZone $tz): string
    {
        return self::local($ts, $tz)->format('D Y-m-d H:i');
    }

    /** Offset of $tz at $ts, e.g. "UTC+1", "UTC+5:30" or "UTC". */
    public static function utcOffset(int $ts, \DateTimeZone $tz): string
    {
        $o = self::local($ts, $tz)->getOffset();
        $m = intdiv(abs($o), 60) % 60;
        return 'UTC' . ($o === 0 ? '' : ($o < 0 ? '-' : '+') . intdiv(abs($o), 3600) . ($m > 0 ? sprintf(':%02d', $m) : ''));
    }

    public static function local(int $ts, \DateTimeZone $tz): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($tz);
    }

    public static function percent(float $p): string
    {
        return $p >= 100.0 ? '100%' : number_format(floor($p * 100) / 100, 2) . '%';
    }
}
