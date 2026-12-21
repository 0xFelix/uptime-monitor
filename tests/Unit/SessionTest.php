<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use UptimeMonitor\Tests\Support\TestCase;
use UptimeMonitor\Web;

final class SessionTest extends TestCase
{
    public function testSessionEndsAfterLifetimeAndOnPasswordChange(): void
    {
        $now = $this->clock->now();
        $session = ['user' => 'admin', 'since' => $now, 'pw' => hash('sha256', $this->config->users['admin'])];
        self::assertTrue(Web::sessionValid($session, $this->config, $now + Web::SESSION_SECONDS - 1));
        self::assertFalse(Web::sessionValid($session, $this->config, $now + Web::SESSION_SECONDS));
        self::assertFalse(Web::sessionValid(['pw' => 'other'] + $session, $this->config, $now));
        self::assertFalse(Web::sessionValid(['user' => 'admin'], $this->config, $now), 'sessions from before this check');
        self::assertFalse(Web::sessionValid(['user' => 'removed'] + $session, $this->config, $now), 'user removed from config');
    }
}
