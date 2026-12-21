<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PDO;

/** Wires the real dependencies together for the web and CLI entry points. */
final class App
{
    public readonly Monitor $monitor;
    public readonly History $history;
    public readonly Login $login;
    public readonly WeeklyReport $weeklyReport;

    private function __construct(
        public readonly Config $config,
        PDO $db,
        public readonly Clock $clock,
        Mailer $mailer,
    ) {
        $this->monitor = new Monitor($config, $db, $clock, $mailer);
        $this->history = new History($config, $db, $clock);
        $this->login = new Login($config, $db, $clock);
        $this->weeklyReport = new WeeklyReport($config, $db, $clock, $this->history, $mailer);
    }

    public static function boot(): self
    {
        $root = dirname(__DIR__);
        // MONITOR_CONFIG lets tests point at a different config.
        $config = Config::load(getenv('MONITOR_CONFIG') ?: $root . '/config/config.php', $root);
        $mailer = $config->mail['transport'] === 'file'
            ? new FileMailer($config->mail['file'])
            : new SmtpMailer($config->mail);
        return new self($config, Database::open($config->database), new SystemClock(), $mailer);
    }
}
