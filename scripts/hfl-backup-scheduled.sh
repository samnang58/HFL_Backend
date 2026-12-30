#!/usr/bin/env bash
# Run the existing backup command with systemd credentials and journal-safe messages.
set -euo pipefail
umask 077

state_dir="${STATE_DIRECTORY:-}"
credential_dir="${CREDENTIALS_DIRECTORY:-}"
if [[ "$state_dir" != /* || ! -d "$state_dir" || "$credential_dir" != /* ||
      ! -r "$credential_dir/mysql.cnf" || ! -r "$credential_dir/mysql-ca.crt" ]]; then
    echo 'HFL MySQL backup failed: missing state directory or credentials' >&2
    exit 1
fi

# Lock a persistent file descriptor for the whole run, including the dump pipeline.
if ! { exec 9>>"$state_dir/.backup.lock"; } 2>/dev/null; then
    echo 'HFL MySQL backup failed: could not open execution lock' >&2
    exit 1
fi
flock --nonblock --conflict-exit-code 75 9 >/dev/null 2>&1 || {
    if [[ "$?" = 75 ]]; then
        echo 'HFL MySQL backup skipped: another backup holds the execution lock' >&2
        exit 75
    fi
    echo 'HFL MySQL backup failed: could not acquire execution lock' >&2
    exit 1
}

if ! (
    export HFL_BACKUP_DIR="$state_dir"
    export HFL_BACKUP_CNF="$credential_dir/mysql.cnf"
    export HFL_BACKUP_CA="$credential_dir/mysql-ca.crt"
    exec bash "$(dirname "$0")/hfl-backup-create.sh"
) >/dev/null 2>&1; then
    echo 'HFL MySQL backup failed: encrypted backup creation did not complete' >&2
    exit 1
fi

echo 'HFL encrypted MySQL backup completed'
