# Clients

A heartbeat is an HTTPS POST to `ping.php` with the host's token, either as
form field `token` or as header `Authorization: Bearer <token>`. Never put the
token into the URL; it would end up in access logs.

Responses: `204` accepted, `401` unknown or invalid token (no difference, so
the endpoint does not reveal which hosts exist), `500` server error.

Send one heartbeat per minute. The examples read the token from a file with
`--data-urlencode token@<file>`, so it never shows up in the process list.
A trailing newline in the file is ignored.

## Manual test with curl

```shell
printf '%s' '<token>' > /tmp/uptime-token
curl --fail --silent --show-error --max-time 10 \
  --data-urlencode token@/tmp/uptime-token \
  -w '%{http_code}\n' https://monitor.example.org/ping.php
```

Prints `204` on success.

## NixOS

Add a systemd service and timer to the host's configuration. The token file
path is a string, not a Nix path, so the token never ends up in the Nix
store. Provide the file with sops-nix or agenix, or place it by hand
(`root:root`, mode `0400`). The service reads it through systemd credentials,
runs with a dynamic user and is sandboxed.

```nix
{ pkgs, ... }:

{
  systemd.services.uptime-ping = {
    description = "uptime-monitor heartbeat";
    wants = [ "network-online.target" ];
    after = [ "network-online.target" ];
    serviceConfig = {
      Type = "oneshot";
      LoadCredential = "token:/run/secrets/uptime-token";
      ExecStart = "${pkgs.curl}/bin/curl --fail --silent --show-error --max-time 10"
        + " --data-urlencode token@%d/token https://monitor.example.org/ping.php";
      # Also implies ProtectSystem=strict, NoNewPrivileges and PrivateTmp.
      DynamicUser = true;
      ProtectHome = true;
      PrivateDevices = true;
      CapabilityBoundingSet = "";
      RestrictAddressFamilies = [ "AF_UNIX" "AF_INET" "AF_INET6" ];
    };
  };

  systemd.timers.uptime-ping = {
    wantedBy = [ "timers.target" ];
    timerConfig = {
      OnCalendar = "*-*-* *:*:00";
      AccuracySec = "1s";
    };
  };
}
```

Check it with:

```shell
systemctl list-timers uptime-ping.timer
journalctl -u uptime-ping.service
```

A scheduled host (e.g. one that is powered on by a timer for a backup) needs
nothing special: the timer starts sending heartbeats when the host boots.

## TrueNAS Scale

TrueNAS keeps cron jobs configured in the UI across updates.

1. Put the token into a file on a pool, readable only by root, e.g. in the
   TrueNAS shell:

   ```shell
   printf '%s' '<token>' > /mnt/<pool>/uptime-token
   chmod 0400 /mnt/<pool>/uptime-token
   ```

   Files on a pool survive updates; files in the system dataset (e.g. `/root`)
   may not.

2. Under **System > Advanced Settings > Cron Jobs**, add a job:

   - Description: `uptime-monitor heartbeat`
   - Command:

     ```shell
     curl --fail --silent --show-error --max-time 10 --data-urlencode token@/mnt/<pool>/uptime-token https://monitor.example.org/ping.php
     ```

   - Run as user: `root`
   - Schedule: custom, every minute (`* * * * *`)
   - Hide standard output: on
   - Hide standard error: on (otherwise TrueNAS may send a mail every minute
     while the monitor is unreachable)
   - Enabled: on

Menu names may differ slightly between TrueNAS versions.
