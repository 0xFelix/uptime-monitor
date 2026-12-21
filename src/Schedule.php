<?php

declare(strict_types=1);

namespace UptimeMonitor;

final class Schedule
{
    /**
     * Start of the most recent weekly slot whose start + $grace is not after $now,
     * looking back at most one week. Slots are in local time, so 08:30 stays 08:30
     * across DST changes. A time inside the spring-forward gap is shifted forward by PHP.
     *
     * @param list<array{weekday: int, time: string}> $slots weekday is ISO-8601 (1 = Monday)
     */
    public static function latestDue(array $slots, \DateTimeZone $tz, int $now, int $grace): ?int
    {
        $today = Format::local($now, $tz)->setTime(0, 0);
        $best = null;
        for ($d = 0; $d <= 7; $d++) {
            $day = $today->modify("-$d days");
            foreach ($slots as $slot) {
                if ((int) $day->format('N') !== $slot['weekday']) {
                    continue;
                }
                [$h, $m] = array_map('intval', explode(':', $slot['time']));
                $start = $day->setTime($h, $m)->getTimestamp();
                if ($start + $grace <= $now && ($best === null || $start > $best)) {
                    $best = $start;
                }
            }
        }
        return $best;
    }
}
