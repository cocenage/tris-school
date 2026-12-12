# Independent OKS watchdog (first stage)

This is an opt-in recovery command. It does not install itself or change the
production scheduler. Validate against the deployed revision before rollout.

From the application directory, as the same Unix account and PHP binary used by
the existing Laravel scheduler:

```sh
php artisan telegram:polling-health
php artisan ops:oks-watchdog
```

The latter checks the age of the last successful Work polling cycle and compares
the expected and stored render hash of today's sent OKS cards with saved OKS
answers. It returns nonzero on stale polling, unsynchronized cards or an error.
It does not send new cards, delete answers, clear locks or reset offsets.

After reviewing the output and testing in staging, `php artisan
ops:oks-watchdog --repair` can retry edits of existing cards directly through
the same synchronization service used by the app. It does not need a queue
worker. There is a per-run lock, at most three edit attempts per run, five-minute
cooldown and three attempts per expected rendering (24-hour cache retention).
The shared application cache and the existing per-card lock must be functional.
The render hash is application-side evidence, not a readback of Telegram.

## Independent timer (example only)

Confirm the production scheduler account, application path and PHP binary with
the actual service configuration. The following sample assumes www-data,
PHP 8.4 and /var/www/tris/current; replace these if the server differs.

`/etc/systemd/system/tris-oks-watchdog.service`:

```ini
[Unit]
Description=TRIS independent OKS watchdog
After=network-online.target

[Service]
Type=oneshot
User=www-data
WorkingDirectory=/var/www/tris/current
ExecStart=/usr/bin/php8.4 artisan ops:oks-watchdog
TimeoutStartSec=120
NoNewPrivileges=true
```

`/etc/systemd/system/tris-oks-watchdog.timer`:

```ini
[Unit]
Description=Check TRIS OKS once per minute

[Timer]
OnBootSec=2min
OnUnitInactiveSec=60s
AccuracySec=5s

[Install]
WantedBy=timers.target
```

After staging acceptance and explicit production approval, install both units,
run systemctl daemon-reload, then systemctl enable --now tris-oks-watchdog.timer.
Inspect journalctl -u tris-oks-watchdog.service -n 50 --no-pager. Initially leave
the command in read-only mode; add --repair to ExecStart only after acceptance.
To stop, disable --now the timer and stop the service. No migrations are needed.

## Outstanding work

- Scheduler and real queue progress heartbeats and bounded service recovery:
  verify actual production unit names and supervisor configuration first.
- Alerting: wire a separately configured notification transport to persistent
  failures, with deduplication and recovery notifications; no secrets in Git.
- Polling stale detection is implemented but polling restart is not automated:
  the command must not launch competing polls or clear polling locks.
- Scope is current-day OKS control cards with saved card answers, not shift-opening
  cards, historical backfills, or complete outage of the VPS.
- Run the Laravel feature suite and staging smoke test before deployment.
