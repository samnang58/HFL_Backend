# Scheduled encrypted MySQL backups

The opt-in timer runs daily at 02:00 in `Asia/Phnom_Penh`. Runs missed while the timer is inactive are skipped. A host that sleeps through the scheduled time can run the backup on resume. Keep schema changes outside the backup window until the dump completes. [systemd timer behavior](https://www.freedesktop.org/software/systemd/man/latest/systemd.timer.html)

The service uses the existing encrypted backup script and stores bundles locally under `/var/lib/hfl-mysql-backup`. Restore verification requires a separate invocation on the restore host. Retention deletion and off-site uploads are disabled. Monitor free space because successful bundles accumulate.

## Install without activation

Use an approved Linux backup host with systemd 247 or newer, current `tzdata`, Bash, util-linux `flock`, MySQL 8.4 client tools (`mysql` and `mysqldump`), `age`, `gzip` and OpenSSL. The host needs an existing private route to a MySQL endpoint whose hostname matches its TLS certificate. The production Compose database uses an internal network, so establish connectivity through the approved private access path before scheduling.

From the repository root on the backup host, install the units and scripts as root-owned files.

```sh
sudo install -d -m 0755 /usr/local/lib/hfl-mysql-backup
sudo install -m 0644 scripts/hfl-backup-create.sh scripts/hfl-backup-common.sh \
  scripts/hfl-backup-scheduled.sh /usr/local/lib/hfl-mysql-backup/
sudo install -m 0644 ops/systemd/hfl-mysql-backup.service \
  ops/systemd/hfl-mysql-backup.timer /etc/systemd/system/
sudo install -d -m 0700 /etc/hfl-mysql-backup
```

Provision these root-owned files with mode `0600` through the approved credential process.

| File in `/etc/hfl-mysql-backup` | Contents |
| --- | --- |
| `backup.env` | The database name and public `age` recipient, using the two assignments below. |
| `mysql.cnf` | A MySQL `[client]` option file with the TLS hostname, port, dedicated backup user, and its credential. Give the account only the permissions needed for the existing schema checks and dump. |
| `mysql-ca.crt` | The trusted CA for the MySQL server certificate. |

```ini
HFL_BACKUP_DB=replace_with_database_name
HFL_BACKUP_RECIPIENT=replace_with_public_age_recipient
```

Keep the restore private key on the authorized restore host. systemd supplies the client option file and CA to the service's dedicated dynamic user. Keep installation files and database credentials out of Git.

Validate the installation and calendar without starting either unit.

```sh
sudo systemd-analyze verify /etc/systemd/system/hfl-mysql-backup.service \
  /etc/systemd/system/hfl-mysql-backup.timer
systemd-analyze calendar '*-*-* 02:00:00 Asia/Phnom_Penh'
sudo systemctl daemon-reload
```

## Activate after approval

Run `sudo systemctl enable --now hfl-mysql-backup.timer` after activation is approved. Check the next run with `systemctl list-timers hfl-mysql-backup.timer`. Use `sudo systemctl disable --now hfl-mysql-backup.timer` to stop future scheduled runs. An active backup can finish independently.

Use `systemctl status hfl-mysql-backup.service` and `sudo journalctl -u hfl-mysql-backup.service` to check results. The journal records generic completion, overlap, and failure messages. systemd marks the service failed if a backup exits with an error or takes longer than four hours. Configure the host monitor to alert on service failures and a missing completion within the daily backup window.

Use the same service for an approved manual backup so it shares the scheduled execution lock. Running the low-level creation script directly bypasses this lock.
