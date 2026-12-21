# uptime-monitor

[![CI](https://github.com/0xFelix/uptime-monitor/actions/workflows/ci.yml/badge.svg)](https://github.com/0xFelix/uptime-monitor/actions/workflows/ci.yml)

A small, self-hosted, push-based uptime monitor that runs on plain shared PHP
webspace.

Your hosts send a heartbeat (an HTTPS request) every minute. When the
heartbeats stop, you get one email; when they come back, one more. A
password-protected status page shows the current state, daily history,
uptime and outages.

<p>
  <img src="docs/screenshots/status-page.png" alt="Status page with four hosts, daily history bars and the outage list" width="510">
  <img src="docs/screenshots/status-page-mobile-dark.png" alt="The status page on a phone in dark mode" width="300">
</p>

## Why

Most uptime monitors check your services from the outside, so the services
must be reachable from the internet, or the monitor needs a server of its
own. This one turns it around: the hosts report in, so it works behind NAT
and firewalls, and it runs on the cheap shared webspace you might already
have. No daemon, no Docker, no external service.

## Features

- **Three host modes:** always online, scheduled (e.g. a backup server that
  boots every Monday at 08:30) and manual (started by hand, never alerts)
- **Email alerts** via SMTP: one mail when a host goes offline or misses its
  scheduled start, one when it is back
- **Weekly report** by email, which also shows that the monitor itself runs
- **Status page** with 30, 90 or 365 days of daily history bars, uptime
  percentages and an outage list
- **Made for phones too:** dark mode (automatic or chosen), add to home
  screen, pull to refresh, updates itself every minute
- **Time zone aware:** schedules use local time, so 08:30 stays 08:30 across
  daylight saving time changes
- **Secure by default:** HTTPS only, hashed tokens and passwords, login
  lockout, CSRF protection, strict Content Security Policy, no external
  resources
- **Small:** plain PHP and SQLite, no framework, configured in one file

Out of scope: response times, checking services from the outside,
maintenance windows, configuration in the browser.

## Requirements

On the webspace:

- PHP 8.5 or newer with `pdo_sqlite`
- Cron jobs, ideally every minute
- An SMTP mailbox for sending mails
- A domain or subdomain with HTTPS
- Apache with `.htaccess` support (for nginx see
  [setup](docs/setup.md#webspace-requirements))

No shell or Composer access is needed on the webspace.

On your computer, to build and deploy: PHP 8.5+ with `pdo_sqlite`,
`mbstring` and `xml`, Composer, make, and [rclone](https://rclone.org) (or
any other way to upload a folder).

On the monitored hosts: anything that can send an HTTPS request every
minute, e.g. `curl` from cron or a systemd timer.

## How it works

- `public/ping.php` receives heartbeats. A host is identified by its secret
  token alone.
- `bin/check.php` runs every minute from cron. It detects missing
  heartbeats, sends the alerts and the weekly report, and deletes old data.
- `public/index.php` is the status page.

| Mode | Normal state | Alerts |
|---|---|---|
| `always` | online | after `offline_after_min` (default 20) without a heartbeat; once more when it is back |
| `scheduled` | offline, starts at set local times | when no heartbeat arrives by start + `offline_after_min`; once more when it starts late |
| `manual` | offline, started by hand | never |

Only `always` hosts count towards uptime and outages. For the others the
status page shows when they ran.

## Quick start

1. Copy `config/config.example.php` to `config/config.php` and fill in mail,
   a login and your hosts ([configuration](docs/setup.md#configuration)).
2. Deploy with `make publish REMOTE=<rclone remote>:<path>`. It checks the
   config, runs the tests, builds and uploads.
3. Point the domain at the app's `public/` directory, enable HTTPS and add
   the cron job ([first-time setup](docs/setup.md#first-time-setup)).
4. Send heartbeats from each host, for example:

   ```shell
   curl --fail --silent --max-time 10 --data-urlencode token@/path/to/token-file \
     https://monitor.example.org/ping.php
   ```

   Setups for NixOS and TrueNAS are in [clients](docs/clients.md).

## Documentation

- [Installation and configuration](docs/setup.md): webspace, cron, config, deployment
- [Clients](docs/clients.md): NixOS, TrueNAS, `curl`
- [Usage and operations](docs/operations.md): status page, mails, troubleshooting, smoke test

## Development

```shell
make test     # installs dependencies, runs PHPStan and PHPUnit
make config   # validates config/config.php
```

`composer.json` pins the platform to PHP 8.5, the lowest supported version,
so Composer only picks packages that run there, even if your local PHP is
newer. A devcontainer (`.devcontainer/`) and CI (`.github/workflows/ci.yml`,
PHP 8.5 and 8.6) run the same `make test`.

Application code is in `src/`, entry points in `public/` (web) and `bin/`
(CLI), tests in `tests/`. The alerting logic is in `src/Monitor.php`,
everything derived for display (uptime, bars, outages) in `src/History.php`.
Both take an injectable clock, so tests can simulate any point in time,
including daylight saving time changes.

## License

[MIT](LICENSE)
