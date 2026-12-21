<?php

declare(strict_types=1);

namespace UptimeMonitor;

interface Mailer
{
    /** Sends a plain text mail to the configured recipient. Throws on failure. */
    public function send(string $subject, string $body): void;
}
