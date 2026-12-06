#!/usr/bin/env bash
# Restore, or restore-TEST, a backup made by deploy/backup.sh (CLAUDE.md §23 A9). Run as root.
#
#   sudo deploy/restore.sh /var/backups/4ceso/4ceso-<stamp>.tar.gz.enc --test   # safe: scratch DB, compare counts
#   sudo deploy/restore.sh /var/backups/4ceso/4ceso-<stamp>.tar.gz.enc --live   # replaces the database + storage
#
# --test never touches the live database or storage: it verifies the checksums, imports into the scratch database
# ${RESTORE_TEST_DB:-db_4ceso_restore_test}, unpacks storage into a temporary folder and prints row counts beside
# the live ones. Paste the output into the restore-test log (DEPLOYMENT.md §7).
set -euo pipefail
umask 077

[[ -f /etc/4ceso/backup.env ]] && source /etc/4ceso/backup.env
APP="${APP_DIR:-/var/www/4ceso}"
PASSFILE="${BACKUP_PASSPHRASE_FILE:-/etc/4ceso/backup.pass}"
TEST_DB="${RESTORE_TEST_DB:-db_4ceso_restore_test}"

FILE="${1:-}"; MODE="${2:---test}"
[[ -f "$FILE" ]] || { echo "usage: $0 <backup.tar.gz.enc> [--test|--live]"; exit 1; }
[[ -r "$PASSFILE" ]] || { echo "passphrase file $PASSFILE missing"; exit 1; }
log() { echo "$(date '+%F %T') $*"; }

if [[ -f "$FILE.sha256" ]]; then
    ( cd "$(dirname "$FILE")" && sha256sum -c "$(basename "$FILE").sha256" )
fi

env_value() { grep -E "^$1=" "$APP/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
LIVE_DB="$(env_value DB_DATABASE)"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" "$(env_value DB_HOST)" > "$WORK/my.cnf"
MYSQL=(mysql --defaults-extra-file="$WORK/my.cnf")

log "decrypting $FILE"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$PASSFILE" -in "$FILE" | gunzip | tar -C "$WORK" -xf -
cat "$WORK/MANIFEST"
for part in db.sql storage.tar env.backup; do
    expected="$(grep "^$part sha256:" "$WORK/MANIFEST" | awk '{print $3}')"
    [[ "$expected" == "$(sha256sum "$WORK/$part" | cut -d' ' -f1)" ]] || { log "checksum mismatch: $part"; exit 2; }
done
log "checksums OK"

TABLES=(users partner_institutions projects activities activity_feedback activity_label_ratings activity_labels
        ml_runs ml_models ml_forecasts feedback_sentiments audit_logs)
count() { "${MYSQL[@]}" -N -e "SELECT COUNT(*) FROM \`$1\`.\`$2\`" 2>/dev/null || echo '-'; }

case "$MODE" in
--test)
    log "restore test into scratch database $TEST_DB"
    "${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$TEST_DB\`; CREATE DATABASE \`$TEST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    "${MYSQL[@]}" "$TEST_DB" < "$WORK/db.sql"
    mkdir -p "$WORK/storage" && tar -C "$WORK/storage" -xf "$WORK/storage.tar"
    printf '\n%-24s %10s %10s\n' table restored live
    for t in "${TABLES[@]}"; do printf '%-24s %10s %10s\n' "$t" "$(count "$TEST_DB" "$t")" "$(count "$LIVE_DB" "$t")"; done
    echo "model artifacts in backup: $(find "$WORK/storage/ml/models" -name model.joblib 2>/dev/null | wc -l)"
    echo "uploads in backup:         $(find "$WORK/storage/public" -type f 2>/dev/null | wc -l)"
    grep -q '^APP_KEY=base64:' "$WORK/env.backup" && echo ".env backup contains APP_KEY: yes" || echo ".env backup contains APP_KEY: NO"
    log "restore test done (live counts can be higher if records were added after the backup)."
    echo "Drop the scratch database: sudo mysql -e 'DROP DATABASE \`$TEST_DB\`'"
    ;;
--live)
    read -r -p "This REPLACES database '$LIVE_DB' and storage/app/{public,ml}. Type RESTORE to continue: " answer
    [[ "$answer" == "RESTORE" ]] || { echo "aborted"; exit 1; }
    php "$APP/artisan" down || true
    systemctl stop 4ceso-queue || true
    "${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$LIVE_DB\`; CREATE DATABASE \`$LIVE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    "${MYSQL[@]}" "$LIVE_DB" < "$WORK/db.sql"
    KEEP="$APP/storage/app/before-restore-$(date +%Y%m%d%H%M%S)"
    mkdir -p "$KEEP" && mv "$APP/storage/app/ml" "$APP/storage/app/public" "$KEEP"/ 2>/dev/null || true
    tar -C "$APP/storage/app" -xf "$WORK/storage.tar"
    cp "$WORK/env.backup" "$APP/.env.from-backup"
    chown -R www-data:www-data "$APP/storage/app" || true
    php "$APP/artisan" config:cache
    systemctl start 4ceso-queue || true
    php "$APP/artisan" up
    log "live restore complete. Previous storage kept in $KEEP."
    log "The backed-up .env is at $APP/.env.from-backup: on a NEW server, copy its APP_KEY into .env."
    ;;
*)
    echo "unknown mode $MODE (use --test or --live)"; exit 1 ;;
esac
