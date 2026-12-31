# Production monitoring

The optional host timer runs read-only checks every five minutes. The service exits before running any probe unless `HFL_MONITOR_ENABLED=1`. Telegram delivery and the scheduler heartbeat require separate opt-ins.

| Check | Signal |
| --- | --- |
| Backend and MySQL | The existing Laravel `/up` route through the private API gateway and the app's MySQL session readiness checks for TLS and foreign-key enforcement. |
| Containers and queue workers | Expected Compose services running without an unhealthy or starting Docker health status. For each expected worker, the monitor also checks its Artisan process. Queue throughput and job failures are outside this process check. |
| Scheduler | A timestamp written by a scheduled Laravel task every minute. A timestamp older than three minutes fails the check. |
| Host resources | One-second Linux CPU sample, available RAM and free space on configured filesystems. Each alerts at 90% usage by default. |
| Scheduled local backups | The systemd timer is active, the latest service result is successful, and the latest due window has both a journal completion message and a published bundle with three nonempty files. Windows start at 02:00 Asia/Phnom Penh and are checked after the 06:15 deadline. A successful manual run through the same service can satisfy the check for its window. Keep journal history across reboots for at least 48 hours. Backup integrity verification and manual R2 upload receipts still use their existing procedures. |

Use Linux with systemd, Python 3.9 or later, and tzdata. The service uses root access to read the system journal and query the local Docker socket. Keep the installed files and settings root-owned. On split hosts use `HFL_MONITOR_SCOPE=runtime` on the Compose host and `HFL_MONITOR_SCOPE=backup` on the backup host. The default is `all`.

## Prepare without activation

```sh
sudo install -D -m 0644 scripts/hfl-monitor.py /usr/local/lib/hfl-monitor/hfl-monitor.py
sudo install -m 0644 ops/systemd/hfl-monitor.{service,timer} /etc/systemd/system/
sudo install -d -m 0700 /etc/hfl-monitor
sudo systemd-analyze verify /etc/systemd/system/hfl-monitor.{service,timer}
```

For review, use these disabled settings in `/etc/hfl-monitor/monitor.env` with mode `0600`.

```ini
HFL_MONITOR_ENABLED=0
HFL_MONITOR_TELEGRAM_ENABLED=0
HFL_MONITOR_SCOPE=all
HFL_MONITOR_COMPOSE_PROJECT=hfl-production-candidate
HFL_MONITOR_PROFILES=
```

List only approved Compose profiles that should be running, using comma-separated values from `telegram-worker,china-waybills,scheduler`. For the scheduler, also set `HFL_MONITOR_SCHEDULER_HEARTBEAT=true` in the Compose environment on its next approved recreation. Wait for its first tick before checking it. Set `HFL_MONITOR_DISK_PATHS` to comma-separated absolute filesystem paths if the defaults differ from the host layout. The defaults cover `/`, the Docker data directory at `/var/lib/docker` on runtime hosts, and `/var/lib/hfl-mysql-backup` on backup hosts. Set `HFL_MONITOR_CPU_PERCENT`, `HFL_MONITOR_RAM_PERCENT`, and `HFL_MONITOR_DISK_PERCENT` as needed.

Optional developer-only Telegram delivery uses systemd credentials. After separate approval, use a service drop-in with the following lines and provision the two root-owned source files with mode `0600` through the credential process. The monitor sends only a fixed summary and failed check names. A host attempts at most one delivery per hour by default, including failed sends, with the timestamp stored in its private state directory. `HFL_MONITOR_ALERT_INTERVAL` sets the interval in seconds, with a minimum of 300. Enable outbound HTTPS to Telegram and set `HFL_MONITOR_TELEGRAM_ENABLED=1` only after approval.

```ini
[Service]
LoadCredential=telegram-token:/etc/hfl-monitor/telegram-token
LoadCredential=telegram-chat-id:/etc/hfl-monitor/telegram-chat-id
```

## Run after approval

Set `HFL_MONITOR_ENABLED=1`, run `sudo systemctl daemon-reload`, and use `sudo systemctl start hfl-monitor.service` for a one-shot check. Inspect `sudo journalctl -u hfl-monitor.service -n 20` before enabling the timer with `sudo systemctl enable --now hfl-monitor.timer`.

For runtime failures, check the named service with `docker compose ps --all` and its private logs. For backup failures, use `systemctl status hfl-mysql-backup.service hfl-mysql-backup.timer` and `sudo journalctl -u hfl-mysql-backup.service`. A missed completion calls for checking the last run, the timer, free space, and journal retention. For a resource failure, check host utilization and the configured filesystems.

Use `sudo systemctl disable --now hfl-monitor.timer` to stop recurring checks. Set `HFL_MONITOR_TELEGRAM_ENABLED=0` to turn off delivery while keeping checks.
