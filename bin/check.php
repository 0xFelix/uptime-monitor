<?php

declare(strict_types=1);

// Cron job, run every minute: detects outages and missed scheduled runs,
// sends the weekly report when due and purges old data.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $app = UptimeMonitor\App::boot();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$lock = fopen(dirname($app->config->database) . '/check.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another check is still running\n");
    exit(0);
}

$failed = false;
foreach ([
    fn () => $app->monitor->check(),
    fn () => $app->weeklyReport->sendIfDue(),
    fn () => $app->monitor->purge(),
] as $step) {
    try {
        $step();
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
