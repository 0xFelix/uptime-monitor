<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Support;

use PDO;
use UptimeMonitor\Config;
use UptimeMonitor\Database;
use UptimeMonitor\History;
use UptimeMonitor\Monitor;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected FixedClock $clock;
    protected FakeMailer $mailer;
    protected PDO $db;
    protected Config $config;
    protected Monitor $monitor;
    protected History $history;
    private static ?string $hash = null;
    private static ?string $otherHash = null;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->mailer = new FakeMailer();
        $this->db = Database::open(':memory:');
        $this->config = Config::fromArray(self::configArray(), '/app');
        $this->monitor = new Monitor($this->config, $this->db, $this->clock, $this->mailer);
        $this->history = new History($this->config, $this->db, $this->clock);
    }

    /** @return array<string, mixed> */
    public static function configArray(): array
    {
        return [
            'timezone' => 'Europe/Berlin',
            'offline_after_min' => 20,
            'retention_days' => 365,
            'mail' => [
                'to' => 'admin@example.org', 'from' => 'monitor@example.org',
                'smtp_host' => 'mail.example.org', 'smtp_port' => 587, 'smtp_secure' => 'tls',
                'smtp_user' => 'monitor@example.org', 'smtp_pass' => 'secret',
            ],
            'users' => [
                'admin' => self::$hash ??= password_hash('correct horse battery', PASSWORD_DEFAULT),
                'other' => self::$otherHash ??= password_hash('other password', PASSWORD_DEFAULT),
            ],
            'weekly_report' => ['weekday' => 'monday', 'time' => '11:00'],
            'hosts' => [
                'main' => ['name' => 'Main', 'mode' => 'always', 'token_hash' => hash('sha256', 'token-main')],
                'weekly' => [
                    'name' => 'Weekly', 'mode' => 'scheduled', 'token_hash' => hash('sha256', 'token-weekly'),
                    'schedule' => [['weekday' => 'monday', 'time' => '08:30']],
                ],
                'manual' => ['name' => 'Manual', 'mode' => 'manual', 'token_hash' => hash('sha256', 'token-manual')],
            ],
        ];
    }

    /** Pings $hostId every minute for $minutes minutes (inclusive of start), running check() each minute. */
    protected function online(string $hostId, int $minutes): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->monitor->ping($hostId);
            $this->monitor->check();
            $this->clock->advance(1);
        }
    }

    /** Runs check() every minute for $minutes minutes without pings. */
    protected function idle(int $minutes): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->clock->advance(1);
            $this->monitor->check();
        }
    }
}
