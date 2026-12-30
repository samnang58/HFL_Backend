# Shared MySQL dump options and checks for backup creation and restore verification.
dump_options=(--single-transaction --quick --hex-blob --no-tablespaces --set-gtid-purged=OFF --triggers --routines --events --skip-comments --order-by-primary)
object_check="SELECT (SELECT COUNT(*) FROM information_schema.views WHERE table_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE())+(SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE())"
column_metadata="SELECT HEX(TABLE_NAME),ORDINAL_POSITION,HEX(COLUMN_NAME),HEX(COLUMN_TYPE),IS_NULLABLE,HEX(COLUMN_DEFAULT),CHARACTER_SET_NAME,COLLATION_NAME,HEX(EXTRA),HEX(GENERATION_EXPRESSION),HEX(COLUMN_COMMENT),COLUMN_KEY,CHARACTER_MAXIMUM_LENGTH,CHARACTER_OCTET_LENGTH,NUMERIC_PRECISION,NUMERIC_SCALE,DATETIME_PRECISION,SRS_ID FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY HEX(TABLE_NAME),ORDINAL_POSITION"

artifact_checksum() {
    local hash
    hash="$(openssl dgst -sha256 -r < "$1" | cut -d' ' -f1)" || return 1
    printf '%s  snapshot.sql.gz.age\n' "$hash"
}
