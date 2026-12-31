#!/usr/bin/env bash
# Creates an encrypted backup using an age recipient. Print the completed directory to stdout.
set -euo pipefail
umask 077
: "${HFL_BACKUP_DIR:?Private encrypted backup directory required}"
: "${HFL_BACKUP_DB:?Database name required}"
: "${HFL_BACKUP_CNF:?Absolute private client option file required}"
: "${HFL_BACKUP_CA:?Trusted MySQL CA file required}"
: "${HFL_BACKUP_RECIPIENT:?age recipient required}"
[[ "$HFL_BACKUP_DB" =~ ^[a-zA-Z0-9_]+$ && "$HFL_BACKUP_DIR" = /* && "$HFL_BACKUP_CNF" = /* ]]
[[ -d "$HFL_BACKUP_DIR" && -f "$HFL_BACKUP_CNF" && -f "$HFL_BACKUP_CA" ]]
for tool in age mysqldump mysql gzip openssl; do command -v "$tool" >/dev/null; done

source "$(dirname "$0")/hfl-backup-common.sh"
src=(--defaults-file="$HFL_BACKUP_CNF" --protocol=TCP --ssl-mode=VERIFY_IDENTITY --ssl-ca="$HFL_BACKUP_CA")
# Require InnoDB and keep schema changes paused while capturing metadata and the dump.
non_innodb="$(mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")"
[[ "$non_innodb" = 0 ]] || { echo 'STOP backup requires InnoDB base tables' >&2; exit 1; }
other_objects="$(mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "$object_check")"
[[ "$other_objects" = 0 ]] || { echo 'Review non-table objects separately' >&2; exit 1; }

staging="$(mktemp -d "$HFL_BACKUP_DIR/.hfl-XXXXXXXX")"
trap 'rm -rf -- "$staging"' EXIT
trap 'exit 1' HUP INT TERM
mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "$column_metadata" | openssl dgst -sha256 -r | cut -d' ' -f1 > "$staging/schema.sha256"
mysqldump "${src[@]}" "${dump_options[@]}" "$HFL_BACKUP_DB" | gzip -c | age -r "$HFL_BACKUP_RECIPIENT" -o "$staging/snapshot.sql.gz.age"
artifact_checksum "$staging/snapshot.sql.gz.age" > "$staging/artifact.sha256"

backup_dir="$HFL_BACKUP_DIR/${staging##*/.}"
[[ ! -e "$backup_dir" && ! -L "$backup_dir" ]]
mv -- "$staging" "$backup_dir"
trap - EXIT
printf '%s\n' "$backup_dir"
