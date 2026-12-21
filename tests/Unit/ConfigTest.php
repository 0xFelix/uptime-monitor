<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use UptimeMonitor\Config;
use UptimeMonitor\Tests\Support\TestCase;

final class ConfigTest extends TestCase
{
    public function testValidConfig(): void
    {
        self::assertSame(1200, $this->config->offlineAfter);
        self::assertSame('/app/data/monitor.sqlite', $this->config->database);
        self::assertSame('Uptime Monitor', $this->config->title);
        self::assertSame([['weekday' => 1, 'time' => '08:30']], $this->config->hosts['weekly']['schedule']);
        self::assertSame([['weekday' => 1, 'time' => '11:00']], $this->config->weeklyReport);
    }

    public function testExampleConfigOnlyFailsOnPlaceholderPasswordHash(): void
    {
        try {
            Config::load(dirname(__DIR__, 2) . '/config/config.example.php', '/app');
            self::fail('expected exception');
        } catch (\RuntimeException $e) {
            self::assertSame("Invalid config:\n- users.admin: must be a password hash, see docs/setup.md", $e->getMessage());
        }
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'missing timezone' => [function ($c) { unset($c['timezone']); return $c; }, 'timezone: must be a valid'];
        yield 'bad threshold' => [fn ($c) => ['offline_after_min' => 0] + $c, 'offline_after_min: must be a positive integer'];
        yield 'missing mail' => [function ($c) { unset($c['mail']); return $c; }, 'mail: missing'];
        yield 'bad smtp_secure' => [function ($c) { $c['mail']['smtp_secure'] = 'none'; return $c; }, "mail.smtp_secure: must be 'tls' or 'ssl'"];
        yield 'no hosts' => [fn ($c) => ['hosts' => []] + $c, 'hosts: must contain at least one host'];
        yield 'invalid mode' => [function ($c) { $c['hosts']['main']['mode'] = 'sometimes'; return $c; }, 'hosts.main.mode: must be one of always, scheduled, manual'];
        yield 'missing name' => [function ($c) { unset($c['hosts']['main']['name']); return $c; }, 'hosts.main.name: must be a non-empty string'];
        yield 'bad host id' => [function ($c) { $c['hosts']['Main Host'] = $c['hosts']['main']; unset($c['hosts']['main']); return $c; }, 'hosts.Main Host: host id must be'];
        yield 'bad token hash' => [function ($c) { $c['hosts']['main']['token_hash'] = 'abc'; return $c; }, 'hosts.main.token_hash: must be a token hash'];
        yield 'duplicate token' => [function ($c) { $c['hosts']['manual']['token_hash'] = $c['hosts']['main']['token_hash']; return $c; }, 'hosts.manual.token_hash: same token as hosts.main'];
        yield 'missing schedule' => [function ($c) { unset($c['hosts']['weekly']['schedule']); return $c; }, "hosts.weekly.schedule: required for mode 'scheduled'"];
        yield 'bad weekday' => [function ($c) { $c['hosts']['weekly']['schedule'][0]['weekday'] = 'mondey'; return $c; }, 'hosts.weekly.schedule[0].weekday: must be a weekday name'];
        yield 'bad time' => [function ($c) { $c['hosts']['weekly']['schedule'][0]['time'] = '8:30'; return $c; }, 'hosts.weekly.schedule[0].time: must be HH:MM'];
        yield 'schedule on always host' => [function ($c) { $c['hosts']['main']['schedule'] = [['weekday' => 'monday', 'time' => '08:30']]; return $c; }, "hosts.main.schedule: only allowed for mode 'scheduled'"];
        yield 'empty title' => [fn ($c) => ['title' => ' '] + $c, 'title: must be a non-empty single-line string'];
        yield 'multi-line title' => [fn ($c) => ['title' => "A\nB"] + $c, 'title: must be a non-empty single-line string'];
        yield 'bad weekly report' => [fn ($c) => ['weekly_report' => ['weekday' => 'monday', 'time' => '25:00']] + $c, 'weekly_report[0].time: must be HH:MM'];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('invalid')]
    public function testInvalidConfigIsRejected(callable $mutate, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        Config::fromArray($mutate(self::configArray()), '/app');
    }

    public function testTokenLookup(): void
    {
        self::assertSame('main', $this->config->hostForToken('token-main'));
        self::assertSame('weekly', $this->config->hostForToken('token-weekly'));
        self::assertNull($this->config->hostForToken('token-wrong'));
        self::assertNull($this->config->hostForToken(''));
    }
}
