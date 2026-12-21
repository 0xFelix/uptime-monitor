<?php

// Copy to config/config.php and fill in. config.php is never committed or
// overwritten by a deploy. Changes take effect on the next request / cron run.

return [
    // Time zone for schedules, the weekly report, mails and the status page.
    // Timestamps are stored in UTC.
    'timezone' => 'Europe/Berlin',

    // A host is offline after this many minutes without a heartbeat. Also the
    // grace period after a scheduled start time.
    'offline_after_min' => 20,

    // Events older than this are deleted.
    'retention_days' => 365,

    // Optional, default: Uptime Monitor. Shown in the browser tab, as page heading
    // and as mail subject prefix, e.g. [Uptime Monitor] host offline.
    // 'title' => 'Uptime Monitor',

    // Optional, default: data/monitor.sqlite (relative to the app directory).
    // 'database' => 'data/monitor.sqlite',

    'mail' => [
        'to' => 'admin@example.org',
        'from' => 'monitor@example.org',
        'smtp_host' => 'mail.example.org',
        'smtp_port' => 587,
        'smtp_secure' => 'tls', // 'tls' (STARTTLS, port 587) or 'ssl' (port 465)
        'smtp_user' => 'monitor@example.org',
        'smtp_pass' => 'change-me',
        // For local testing only: write mails to a file instead of sending them.
        // 'transport' => 'file', 'file' => '/tmp/monitor-mails.jsonl',
    ],

    // Status page logins: username => password hash.
    'users' => [
        'admin' => 'see docs/setup.md, password hash',
    ],

    // When check.php sends the weekly report (local time).
    'weekly_report' => ['weekday' => 'monday', 'time' => '11:00'],

    // Host ids (array keys) are internal; only lowercase letters, digits, '-' and '_'.
    // token_hash: see docs/setup.md, host tokens. Each host needs its own token.
    // mode:
    //   always    - should always be online; alerts when offline
    //   scheduled - starts at the given local times; alerts when a start is missed
    //   manual    - started by hand; never alerts
    'hosts' => [
        'server' => [
            'name' => 'Server',
            'mode' => 'always',
            'token_hash' => '0000000000000000000000000000000000000000000000000000000000000001',
        ],
        'backup-weekly' => [
            'name' => 'Backup (weekly)',
            'mode' => 'scheduled',
            'schedule' => [
                ['weekday' => 'monday', 'time' => '08:30'],
            ],
            'token_hash' => '0000000000000000000000000000000000000000000000000000000000000002',
        ],
        'backup-manual' => [
            'name' => 'Backup (manual)',
            'mode' => 'manual',
            'token_hash' => '0000000000000000000000000000000000000000000000000000000000000003',
        ],
        'offsite' => [
            'name' => 'Offsite',
            'mode' => 'always',
            'token_hash' => '0000000000000000000000000000000000000000000000000000000000000004',
        ],
    ],
];
