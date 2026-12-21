# Installation and configuration

## Webspace requirements

- Apache (the `.htaccess` files need it; on nginx, serve only `public/` and add an HTTPS redirect yourself)
- PHP 8.5 or newer with `pdo_sqlite` (web and cron)
- Cron jobs, ideally every minute
- An SMTP mailbox for sending mails
- A domain or subdomain (ideally with its document root set to a subdirectory)
- HTTPS (e.g. a Let's Encrypt certificate from the hoster's panel)

No shell or Composer access is needed on the webspace.

## Directory layout

The whole app is uploaded to one directory, e.g. `uptime-monitor/`. Only its
`public/` subdirectory is meant to be reachable from the web:

```
uptime-monitor/
  bin/       cron job and weekly report (not web reachable)
  config/    config.php (not web reachable)
  data/      monitor.sqlite, sessions/ (not web reachable, must be writable by PHP)
  src/
  vendor/
  public/    <- document root of the domain
```

**Document root on `public/` (preferred):** set the domain's document root
to `uptime-monitor/public` in the hoster's panel.

**Document root on the app directory:** if the hoster does not allow a
subdirectory, the `.htaccess` in the app directory rewrites all requests into
`public/` and blocks the rest. The downside: config, database and vendor are
then inside the web root and protected only by `.htaccess`. If it ever stops
being applied (other hoster, nginx, `AllowOverride None`), the database
becomes downloadable. `config.php` is executed, not shown.

Either way, every non-public directory also contains a `.htaccess` with
`Require all denied`.

## First-time setup

1. Generate the [password hash](#password-hash) for the status page and a
   [token](#host-tokens) for each host.

2. Create the config from the example and fill it in (see below):

   ```shell
   cp config/config.example.php config/config.php
   ```

3. Deploy (see [deployment](#deployment)); this uploads the config too.

4. Set the document root (see above) and enable HTTPS for the domain.

5. Create the cron job in the hoster's panel: run `bin/check.php` with the
   PHP CLI every minute, e.g.

   ```
   * * * * *  php /path/to/uptime-monitor/bin/check.php
   ```

   Hoster panels often ask for the script path and PHP version instead of a
   command line. Choose the same PHP version as for the website. The weekly
   report is sent by this job as well; no second cron job is needed.

6. Wait for the weekly report: the first cron run sends it right away, which
   shows that cron and mail work.

7. Set up the clients and follow the [smoke test](operations.md#smoke-test).

The database is created automatically on the first request or cron run.

## Configuration

All configuration is in `config/config.php`, a PHP file returning an array.
It is validated on every load; with an invalid config, pages answer
"Service unavailable", cron runs fail and the error message lists every
problem. `make config` checks it locally; `make publish` refuses an invalid
config.

| Option | Meaning |
|---|---|
| `timezone` | Time zone for schedules, mails and the status page, e.g. `Europe/Berlin` |
| `offline_after_min` | Minutes without a heartbeat until a host is offline; also the grace period after a scheduled start |
| `retention_days` | Events older than this are deleted (default 365) |
| `title` | Optional title for the browser tab, page heading and mail subject prefix (default `Uptime Monitor`) |
| `database` | Optional path of the SQLite file, relative to the app directory (default `data/monitor.sqlite`) |
| `mail.to`, `mail.from` | Recipient and sender address |
| `mail.smtp_host`, `mail.smtp_port` | SMTP server, e.g. port 587 |
| `mail.smtp_secure` | `tls` (STARTTLS, port 587) or `ssl` (port 465) |
| `mail.smtp_user`, `mail.smtp_pass` | SMTP login, usually the mailbox address and its password |
| `users` | Status page logins, `'username' => '<password hash>'`, see [password hash](#password-hash) |
| `weekly_report` | `weekday` and `time` (local) of the weekly report |
| `hosts` | One entry per host, see below |

Each host:

| Option | Meaning |
|---|---|
| key | Internal host id: lowercase letters, digits, `-`, `_` |
| `name` | Display name in mails and on the status page |
| `mode` | `always`, `scheduled` or `manual` (see [README](../README.md#how-it-works)) |
| `token_hash` | See [host tokens](#host-tokens); each host needs its own token |
| `schedule` | `scheduled` only: list of `['weekday' => 'monday', 'time' => '08:30']` |

### SMTP

Create a dedicated mailbox for the monitor (e.g. `monitor@example.org`) in the
hoster's panel and use it as `from`, `smtp_user` and `smtp_pass`. Sending
through an authenticated mailbox of your own domain keeps the mails out of
spam folders. Most hosters use port 587 with STARTTLS; the server name is in
the hoster's mail documentation.

### Adding a host

1. Generate a [token](#host-tokens).
2. Add an entry under `hosts` with the hash, upload the config.
3. Put the token on the host and set up the client.

A new host shows "Never seen" until its first heartbeat. It does not alert
before that, and a `scheduled` host is only checked for slots after it was
added.

### Password hash

Prints the hash for an entry in `users`; the password is not echoed:

```shell
stty -echo; php -r 'echo password_hash(rtrim(fgets(STDIN), "\r\n"), PASSWORD_DEFAULT), "\n";'; stty echo
```

Use a long, random password. To change it, replace the hash and deploy
(`make publish`); this signs out that user's sessions. Removing a user signs
out theirs.

### Host tokens

Prints a random token and its hash:

```shell
php -r '$t = bin2hex(random_bytes(32)); echo "token: $t\nhash:  ", hash("sha256", $t), "\n";'
```

The hash goes into the host's `token_hash`, the token onto the host (see
[clients](clients.md)). Keep the token secret; it is stored nowhere else. To
rotate a token, generate a new one and replace both.

## Deployment

Deployment uses `rclone` with an SFTP remote to the webspace, set up once with
`rclone config`. Pass the remote and the path of the app directory as
`REMOTE`:

```shell
make publish REMOTE=mywebspace:uptime-monitor
```

To avoid typing it each time, put `REMOTE=mywebspace:uptime-monitor` into a
file `deploy.env` in the project directory (ignored by git).

`make publish`:

1. stops if `config/config.php` is missing or invalid,
2. runs all tests and stops if any fail,
3. builds `build/` with the runtime files, the config and production
   dependencies only,
4. syncs `build/` to the remote with `rclone sync`.

Your local `config/config.php` is the source of truth: edit it and run
`make publish`. `rclone sync` deletes remote files that are not in `build/`,
except the contents of `data/`, so the database is kept.

Without rclone, run `make test` and `make build` and upload `build/` with any
tool, never overwriting or deleting `data/` on the server.
