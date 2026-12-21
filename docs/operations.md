# Usage and operations

## Status page

Sign in with a username and password from `users` in the config. After 5 failed
attempts from one IP address, logins from it are blocked for 15 minutes.
A sign-in lasts 30 days, also across browser restarts.

- **Banner:** green when all is well, red when a host needs attention. The
  browser tab shows the same as a green or red icon, and the title starts
  with e.g. "(1 down)". The page updates itself every minute.
  Added to a phone's home screen, it gets a fixed icon that does not show
  the status; opened from there, pull down to reload. The footer shows when
  the page was last updated.
- **Theme:** the round button top right switches between auto (follows the
  device), light and dark. Saved per browser in a cookie.
- **Status per host:**
  - green "Online": heartbeats arrive
  - red "Offline": an `always` host is down
  - red "Did not start": a `scheduled` host missed its last start
  - grey "Offline (expected)": a `scheduled` or `manual` host is off, which is normal
  - grey "Never seen": no heartbeat yet
- **Last seen:** time since the last heartbeat; hover or tap it for the date
  and time.
- **History bars**, one per local calendar day, today on the right:
  - green: online all day
  - red: at least one outage that day (`always`), or a missed scheduled start
  - dark grey: a `scheduled` or `manual` host ran that day
  - light grey: no data, or expected offline

  Hover or tap a bar for the day's details. Choose 30, 90 or 365 days at the
  top; by default phones show 30 and larger screens 90 days.
- **Uptime** (`always` hosts): share of the selected range without outage,
  counted from the first heartbeat on.
- **Outages:** all outages of `always` hosts and missed scheduled starts
  during the retention period, newest first.

An outage starts at the last heartbeat, not when it was detected, and ends
with the next heartbeat. With heartbeats every minute, times are accurate to
about a minute.

## Mails

Plain text, times in the configured time zone.

| Subject | Meaning |
|---|---|
| `[<title>] <host> offline` | An `always` host sent no heartbeat for `offline_after_min` |
| `[<title>] <host> back online (down 1 h 12 min)` | It is back; the duration counts from its last heartbeat |
| `[<title>] <host> did not start` | A `scheduled` host sent no heartbeat between its start time and start + `offline_after_min` |
| `[<title>] <host> started (1 h 15 min late)` | It started after all |
| `[<title>] Weekly report, week 52` | Weekly summary, see below |

There is at most one alert and one recovery mail per outage or missed start.
If sending an alert fails, the cron job retries it every minute, so alerts
are not lost while SMTP is briefly unavailable. A failed recovery mail is
only logged; the heartbeat is recorded anyway.

### Weekly report

Sent by the check cron job at the configured `weekly_report` time, and once
right after installation. It lists
for the past 7 days: uptime and outages of `always` hosts, the runs and missed
starts of `scheduled` hosts, and the last run of `manual` hosts.

The report also shows that the monitor itself works. **If it does not
arrive, check the webspace, the cron job and the mail settings.**

To send it as a test mail, run `rm -f data/monitor.sqlite* && php bin/check.php`
locally with the live config: a fresh database sends the report on its first
run. This only touches the local database; hosts there are "never seen", so
no alerts go out.

## Smoke test

After the first deployment:

1. Send a heartbeat with `curl` ([clients](clients.md#manual-test-with-curl));
   expect `204`. A wrong token must give `401`.
2. The weekly report from the first cron run must arrive.
3. Open the status page. Without login it must redirect to the login page.
   After login the host must be "Online".
4. Check that only `public/` is served: `https://monitor.example.org/config/config.php`,
   `https://monitor.example.org/data/monitor.sqlite` and
   `https://monitor.example.org/vendor/autoload.php` must give `404` (or
   `403`), never a download. `http://` must redirect to `https://`.
5. In the browser devtools (network tab), reload the status page: all
   requests must go to your own domain.
6. Look at the page on a phone, a tablet and a desktop, in light and dark
   mode.
7. Stop a client for 20 minutes (or set a lower `offline_after_min`
   temporarily) and wait for the offline and recovery mails.

## Troubleshooting

**Weekly report or other mails missing**
Check the spam folder and the cron job in the hoster's panel (path, PHP
version, its log or mail output). Send a [test mail](#weekly-report)
locally to check the SMTP settings. Errors of the cron job and of `ping.php` are written
to PHP's error log on the webspace.

**Host wrongly reported offline**
Check on the host whether heartbeats are sent (`journalctl -u
uptime-ping.service` on NixOS, the cron job on TrueNAS) and whether the manual
`curl` test gives `204`. A `401` means the token on the host does not match
the hash in the config. If heartbeats stop briefly at times, the host's
network or DNS may be flaky; consider a higher `offline_after_min`.

**Ping returns 401 although the token is right**
Some hosting setups drop the `Authorization` header. Send the token as form
field (`--data-urlencode token@<file>`), as the client examples do.

**Redirect loop on the status page**
The webspace terminates HTTPS in a way PHP does not see (`$_SERVER['HTTPS']`
not set). Ask the hoster or adjust `Web::isHttps()`.

**"Service unavailable"**
The config is invalid or the database cannot be opened. The reason is in
PHP's error log; locally, `make config` shows config errors.

## Backups and moving

All state is in `data/monitor.sqlite` (plus `-wal`/`-shm` files while in
use). `data/sessions/` holds the sign-ins; without it you just sign in again. To back it up or move it, copy the files while no cron job runs,
e.g. by pausing the cron job for a minute:

```shell
rclone copy mywebspace:uptime-monitor/data/ ./backup/
```

To move the monitor, deploy to the new place (this brings the config), copy
`data/monitor.sqlite`, then point the clients' URL to the new domain.
