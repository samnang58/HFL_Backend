#!/usr/bin/env bash
# Run only on a controlled backup host with MySQL 8.4 clients and age.
set -euo pipefail
umask 077
: "${HFL_BACKUP_DIR:?Private encrypted backup directory required}"
: "${HFL_BACKUP_DB:?Database name required}"
: "${HFL_BACKUP_CNF:?Absolute private client option file required}"
: "${HFL_BACKUP_CA:?Trusted MySQL CA file required}"
: "${HFL_BACKUP_RECIPIENT:?age recipient required}"
: "${HFL_RESTORE_IDENTITY:?age identity for isolated restore check required}"
[[ "$HFL_BACKUP_DB" =~ ^[a-zA-Z0-9_]+$ && "$HFL_BACKUP_DIR" = /* && "$HFL_BACKUP_CNF" = /* ]]
[[ -f "$HFL_BACKUP_CNF" && -f "$HFL_BACKUP_CA" && -f "$HFL_RESTORE_IDENTITY" ]]
[[ -d "$HFL_BACKUP_DIR" && -z "${DOCKER_HOST:-}" && -z "${DOCKER_CONTEXT:-}" ]]
[[ "$(docker context inspect "$(docker context show)" --format '{{.Endpoints.docker.Host}}')" = unix://* ]]
image="$(docker image inspect mysql:8.4 --format '{{.Id}}')"
for tool in python3 age mysqldump mysql gzip openssl; do command -v "$tool" >/dev/null; done
dir="$(mktemp -d "$HFL_BACKUP_DIR/hfl-XXXXXXXX")"
printf 'Backup directory %s\n' "$dir"
src=(--defaults-file="$HFL_BACKUP_CNF" --protocol=TCP --ssl-mode=VERIFY_IDENTITY --ssl-ca="$HFL_BACKUP_CA")
opts=(--single-transaction --quick --hex-blob --no-tablespaces --set-gtid-purged=OFF --triggers --routines --events --skip-comments --order-by-primary)
# Require a consistent InnoDB snapshot. Quiesce DDL and writes for the drill.
[[ "$(mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")" = 0 ]]
tool="$(cd "$(dirname "$0")" && pwd)/hfl-dump-digest.py"
[[ -f "$tool" ]]
# Reject objects not covered by the HFL base-table verifier.
guard="SELECT (SELECT COUNT(*) FROM information_schema.views WHERE table_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE())"
[[ "$(mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "$guard")" = 0 ]] || { echo 'Review non-table objects separately'; exit 1; }
metadata="SELECT HEX(TABLE_NAME),ORDINAL_POSITION,HEX(COLUMN_NAME),HEX(COLUMN_TYPE),IS_NULLABLE,HEX(COLUMN_DEFAULT),CHARACTER_SET_NAME,COLLATION_NAME,HEX(EXTRA),HEX(GENERATION_EXPRESSION),HEX(COLUMN_COMMENT),COLUMN_KEY,CHARACTER_MAXIMUM_LENGTH,CHARACTER_OCTET_LENGTH,NUMERIC_PRECISION,NUMERIC_SCALE,DATETIME_PRECISION,SRS_ID FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY HEX(TABLE_NAME),ORDINAL_POSITION"
schema="$(mysql "${src[@]}" -NB "$HFL_BACKUP_DB" -e "$metadata" | openssl dgst -sha256 -r | cut -d' ' -f1)"
mysqldump "${src[@]}" "${opts[@]}" "$HFL_BACKUP_DB" | gzip -c | age -r "$HFL_BACKUP_RECIPIENT" -o "$dir/snapshot.sql.gz.age"
decode() { age -d -i "$HFL_RESTORE_IDENTITY" "$dir/snapshot.sql.gz.age" | gzip -dc; }
digest="$(decode | python3 -I "$tool")"
# Database name is unchanged inside a new, network-isolated, disposable server.
MYSQL_ROOT_PASSWORD="$(openssl rand -hex 32)"
export MYSQL_ROOT_PASSWORD
cid="$(docker run --pull=never --rm -d --network=none --tmpfs "/var/lib/mysql:rw,size=${HFL_TMPFS_SIZE:-2g}" -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE="$HFL_BACKUP_DB" "$image" --mysqlx=OFF --skip-log-bin --event-scheduler=OFF --local-infile=OFF)"
trap 'docker stop -t 30 "$cid" >/dev/null' EXIT
unset MYSQL_ROOT_PASSWORD
sandbox_mysql() {
    docker exec -i "$cid" sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mysql -uroot -h127.0.0.1 -NB "$MYSQL_DATABASE" "$@"' sh "$@"
}
for ((i=0;i<100;i++)); do
    if sandbox_mysql -e 'SELECT 1' </dev/null >/dev/null 2>&1; then break; fi
    sleep 1
done
sandbox_mysql -e 'SELECT 1' </dev/null >/dev/null
decode | sandbox_mysql --binary-mode
[[ "$(sandbox_mysql -e "$guard" </dev/null)" = 0 ]]
[[ "$(sandbox_mysql -e "$metadata" </dev/null | openssl dgst -sha256 -r | cut -d' ' -f1)" = "$schema" ]] || { echo 'STOP column metadata differs'; exit 1; }
restored="$(docker exec "$cid" sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mysqldump -uroot "$@" "$MYSQL_DATABASE"' sh "${opts[@]}" | python3 -I "$tool")"
[[ "$restored" = "$digest" ]] || { echo 'STOP restored dump differs, review before use'; exit 1; }
sandbox_mysql -e 'SELECT COUNT(*) FROM users; SELECT COUNT(*) FROM customers; SELECT COUNT(*) FROM packages; SELECT COUNT(*) FROM invoices; SELECT COUNT(*) FROM payments;' </dev/null > "$dir/counts.txt"
# mysql:8.4 may omit mysqlcheck. Use the equivalent server-side CHECK TABLE
# on every restored base table, and require an explicit OK for every check.
check_count="$(sandbox_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE'" </dev/null)"
[[ "$check_count" =~ ^[1-9][0-9]*$ ]]
[[ "$(sandbox_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_NAME NOT REGEXP '^[A-Za-z0-9_]+$'" </dev/null)" = 0 ]]
sandbox_mysql -e "SELECT CONCAT('CHECK TABLE ',CHAR(96),TABLE_NAME,CHAR(96),';') FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME" </dev/null | sandbox_mysql > "$dir/table-check.txt"
awk -F '\t' -v expected="$check_count" 'NF != 4 || $2 != "check" || $3 != "status" || $4 != "OK" { bad=1 } END { exit (bad || NR != expected) }' "$dir/table-check.txt" || { echo 'STOP restored table check failed'; exit 1; }
openssl dgst -sha256 "$dir/snapshot.sql.gz.age" > "$dir/artifact.sha256"
printf 'VERIFIED %s\n' "$(date -u +%FT%TZ)" > "$dir/status"
cat "$dir/status"
