# Instructions

- Always sign off git commits with `-s` (e.g. `git commit -s -m "..."`)
- Use plain ASCII characters only - no em dashes, smart quotes, smileys, or other Unicode punctuation. Prefer single dashes (`-`) over em dashes.
- Prefer conciseness and brevity in code comments, commit messages, and prose as long as it does not sacrifice clarity or context.
- Keep it minimal: no features, options or abstractions nobody asked for.

# Project

Push-based uptime monitor for shared PHP webhosting. Hosts send a heartbeat
every minute; a cron job mails when heartbeats stop. Password-protected
status page. See README.md and docs/ for usage.

## Stack

- PHP >= 8.5 (Composer platform pinned to 8.5, the lowest supported)
- SQLite via PDO, PHPMailer over SMTP
- PHPUnit 13 for testing, PHPStan level 8 for static analysis
- No frontend framework, no external resources (CSP `'self'` only)

## Layout

- `src/` - Application code (PSR-4 namespace `UptimeMonitor\`)
- `public/` - Web root: `ping.php` (heartbeats), `index.php` (status page),
  login, logout, assets
- `bin/check.php` - Cron job, CLI only: alerts, weekly report, purge
- `config/` - `config.example.php`; `config.php` is gitignored and deployed
- `data/` - SQLite database, cron lock and `sessions/` (runtime, never deployed)
- `tests/Unit/`, `tests/Integration/` (PHP built-in server), `tests/Support/`
- `.htaccess` (root) - only used when the document root is the app
  directory; rewrites into `public/`

## Commands

- `make test` - Install dependencies if needed, run PHPStan, PHPUnit
- `make config` - Validate `config/config.php`
- `make publish REMOTE=<rclone remote>:<path>` - Test, build, deploy
  (`REMOTE` can also be set in the ignored `deploy.env`)
- `MONITOR_CONFIG=<config> php -S localhost:8080 -t public/` - Dev server

Always run `make test` before submitting changes.

## Design notes

- Alert logic is in `Monitor`, everything derived for display (uptime, bars,
  outages) in `History`. Both take an injectable `Clock`; tests use
  `FixedClock` and `FakeMailer`.
- Timestamps are stored in UTC; schedules, mails and the page use the
  configured time zone (`Schedule::latestDue()` handles DST).
- Mails are queued during evaluation. Cron sends them inside the host's
  transaction (a failed alert rolls back and is retried); a ping sends them
  after commit (a heartbeat is never lost; failures are only logged).
- Security headers are sent from PHP (`Web::securityHeaders()`); `.htaccess`
  only does rewrites, access denial and `nosniff` for static files.
- The CSP forbids inline scripts and `style` attributes: JS goes in
  `public/assets/app.js`, styles in `style.css`. The theme comes from a
  cookie and is rendered by PHP (`Web::theme()`), so pages do not flash.
- Sessions (`Web`) end `SESSION_SECONDS` after sign-in, even when in use,
  and when the user's password hash changes. They are stored in
  `data/sessions/`, not the hoster's shared session directory.
- `app.js` updates the status page in place every minute (no full reload)
  and adds pull-to-refresh when opened from the home screen. It has no
  tests: check UI changes in a browser, e.g. headless Chromium screenshots.
- The PNG icons in `public/assets/` were rendered once from an SVG that is
  not kept; redraw them if the design changes.
