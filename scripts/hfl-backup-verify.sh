#!/usr/bin/env bash
# Verify an existing backup in disposable MySQL on an isolated restore host.
set -euo pipefail
umask 077
mode=standard
if [[ "${1:-}" = --legacy ]]; then
    mode=legacy
    shift
fi
dir="${1:?Usage: hfl-backup-verify.sh [--legacy] /absolute/backup/directory}"
: "${HFL_BACKUP_DB:?Database name required}"
: "${HFL_RESTORE_IDENTITY:?age identity for isolated restore check required}"
[[ "$#" = 1 && "$HFL_BACKUP_DB" =~ ^[a-zA-Z0-9_]+$ && "$dir" = /* && -d "$dir" && -f "$HFL_RESTORE_IDENTITY" ]]
[[ -z "${DOCKER_HOST:-}" && -z "${DOCKER_CONTEXT:-}" ]]
for tool in docker python3 age gzip openssl; do command -v "$tool" >/dev/null; done
source "$(dirname "$0")/hfl-backup-common.sh"
tool="$(cd "$(dirname "$0")" && pwd)/hfl-dump-digest.py"

recorded_checksum="$(cat "$dir/artifact.sha256")"
if [[ "$mode" = legacy ]]; then
    [[ ! -e "$dir/schema.sha256" && ! -L "$dir/schema.sha256" ]] || { echo 'STOP legacy mode requires a historical bundle without a schema checksum' >&2; exit 1; }
    legacy_checksum='^SHA(2?-?256)\(.+\)=[[:blank:]]+([a-f0-9]{64})$'
    [[ "$recorded_checksum" =~ $legacy_checksum ]] || { echo 'STOP expected a historical OpenSSL checksum' >&2; exit 1; }
    recorded_checksum="${BASH_REMATCH[2]}  snapshot.sql.gz.age"
    schema_check=unavailable-historical
else
    [[ -f "$dir/schema.sha256" ]] || { echo 'STOP schema checksum missing; historical bundles require explicit --legacy mode' >&2; exit 1; }
    schema="$(cat "$dir/schema.sha256")"
    [[ "$schema" =~ ^[a-f0-9]{64}$ ]] || { echo 'STOP invalid schema checksum' >&2; exit 1; }
    schema_check=matched
fi
[[ "$(docker context inspect "$(docker context show)" --format '{{.Endpoints.docker.Host}}')" = unix://* ]]
image="$(docker image inspect mysql:8.4 --format '{{.Id}}')"
reports="$(mktemp -d "$dir/.verify-XXXXXXXX")"
cid=''
cleanup() {
    if [[ -n "$cid" ]]; then docker stop -t 30 "$cid" >/dev/null || true; fi
    if [[ -n "$reports" ]]; then rm -rf -- "$reports"; fi
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

# Verify and restore the same encrypted copy, even if the input is replaced during the drill.
snapshot="$reports/snapshot.sql.gz.age"
cp -- "$dir/snapshot.sql.gz.age" "$snapshot"
checksum="$(artifact_checksum "$snapshot")"
[[ "$checksum" = "$recorded_checksum" ]] || { echo 'STOP backup checksum differs' >&2; exit 1; }
decode() { age -d -i "$HFL_RESTORE_IDENTITY" "$snapshot" | gzip -dc; }
digest="$(decode | python3 -I "$tool")"
# Database name is unchanged inside a new, network-isolated, disposable server.
MYSQL_ROOT_PASSWORD="$(openssl rand -hex 32)"
export MYSQL_ROOT_PASSWORD
cid="$(docker run --pull=never --rm -d --network=none --read-only --log-driver=none \
    --tmpfs "/var/lib/mysql:rw,size=${HFL_TMPFS_SIZE:-2g}" \
    --tmpfs "/tmp:rw,nosuid,nodev,mode=1777,size=${HFL_TMPFS_SIZE:-2g}" \
    --tmpfs /run/mysqld:rw,nosuid,nodev,size=16m \
    -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE="$HFL_BACKUP_DB" "$image" \
    --socket=/run/mysqld/mysqld.sock --tmpdir=/tmp --secure-file-priv=NULL \
    --mysqlx=OFF --skip-log-bin --event-scheduler=OFF --local-infile=OFF)"
unset MYSQL_ROOT_PASSWORD
sandbox_mysql() {
    docker exec -i "$cid" sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mysql -uroot -h127.0.0.1 -NB "$MYSQL_DATABASE" "$@"' sh "$@"
}
for ((i=0;i<100;i++)); do
    if sandbox_mysql -e 'SELECT 1' </dev/null >/dev/null 2>&1; then break; fi
    sleep 1
done
sandbox_mysql -e 'SELECT 1' </dev/null >/dev/null
if ! (decode | sandbox_mysql --binary-mode) >/dev/null 2>&1; then
    echo 'STOP database import failed' >&2
    exit 1
fi
[[ "$(sandbox_mysql -e "$object_check" </dev/null)" = 0 ]]
if [[ "$mode" = standard ]]; then
    restored_schema="$(sandbox_mysql -e "$column_metadata" </dev/null | openssl dgst -sha256 -r | cut -d' ' -f1)"
    [[ "$restored_schema" = "$schema" ]] || { echo 'STOP column metadata differs' >&2; exit 1; }
fi
restored="$(docker exec "$cid" sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mysqldump -uroot "$@" "$MYSQL_DATABASE"' sh "${dump_options[@]}" | python3 -I "$tool")"
[[ "$restored" = "$digest" ]] || { echo 'STOP restored dump differs, review before use' >&2; exit 1; }
sandbox_mysql -e 'SELECT COUNT(*) FROM users; SELECT COUNT(*) FROM customers; SELECT COUNT(*) FROM packages; SELECT COUNT(*) FROM invoices; SELECT COUNT(*) FROM payments;' </dev/null > "$reports/counts.txt"
# mysql:8.4 may omit mysqlcheck. Use the equivalent server-side CHECK TABLE
# on every restored base table, and require an explicit OK for every check.
check_count="$(sandbox_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE'" </dev/null)"
[[ "$check_count" =~ ^[1-9][0-9]*$ ]]
[[ "$(sandbox_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_NAME NOT REGEXP '^[A-Za-z0-9_]+$'" </dev/null)" = 0 ]]
sandbox_mysql -e "SELECT CONCAT('CHECK TABLE ',CHAR(96),TABLE_NAME,CHAR(96),';') FROM information_schema.tables WHERE table_schema=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME" </dev/null | sandbox_mysql > "$reports/table-check.txt"
awk -F '\t' -v expected="$check_count" 'NF != 4 || $2 != "check" || $3 != "status" || $4 != "OK" { bad=1 } END { exit (bad || NR != expected) }' "$reports/table-check.txt" || { echo 'STOP restored table check failed' >&2; exit 1; }
rm -f -- "$snapshot"
printf '%s\n' "$checksum" > "$reports/artifact.sha256"
printf 'VERIFIED %s\ncolumn_metadata=%s\n' "$(date -u +%FT%TZ)" "$schema_check" > "$reports/status"
result="$dir/verification-${checksum%% *}-${reports##*-}"
[[ ! -e "$result" && ! -L "$result" ]]
mv -- "$reports" "$result"
reports=''
printf '%s\n' "$result"
