<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use UptimeMonitor\Login;
use UptimeMonitor\Tests\Support\TestCase;

final class LoginTest extends TestCase
{
    public function testLockoutAfterFiveFailures(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $login = new Login($this->config, $this->db, $this->clock);
        self::assertSame('ok', $login->attempt('1.2.3.4', 'admin', 'correct horse battery'));
        for ($i = 0; $i < 4; $i++) {
            self::assertSame('invalid', $login->attempt('1.2.3.4', 'admin', 'wrong'));
        }
        self::assertSame('locked', $login->attempt('1.2.3.4', 'wrong-user', 'correct horse battery'));
        self::assertSame('locked', $login->attempt('1.2.3.4', 'admin', 'correct horse battery'), 'locked even with the right password');
        self::assertSame('ok', $login->attempt('5.6.7.8', 'admin', 'correct horse battery'), 'other IPs are not affected');

        $this->clock->advance(15);
        self::assertSame('ok', $login->attempt('1.2.3.4', 'admin', 'correct horse battery'));
    }

    public function testEachUserHasOwnPassword(): void
    {
        $login = new Login($this->config, $this->db, $this->clock);
        self::assertSame('ok', $login->attempt('1.2.3.4', 'other', 'other password'));
        self::assertSame('invalid', $login->attempt('1.2.3.4', 'other', 'correct horse battery'), "admin's password");
        self::assertSame('invalid', $login->attempt('1.2.3.4', 'nobody', 'correct horse battery'), 'unknown user');
    }

    public function testOldFailuresAreForgotten(): void
    {
        $this->clock->at('2026-06-10 10:00');
        $login = new Login($this->config, $this->db, $this->clock);
        for ($i = 0; $i < 4; $i++) {
            $login->attempt('1.2.3.4', 'admin', 'wrong');
        }
        $this->clock->advance(16);
        self::assertSame('invalid', $login->attempt('1.2.3.4', 'admin', 'wrong'));
    }
}
