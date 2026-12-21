<?php

declare(strict_types=1);

namespace UptimeMonitor;

/** Source of "now", injectable so tests can simulate any point in time. */
interface Clock
{
    /** Current Unix timestamp (UTC). */
    public function now(): int;
}
