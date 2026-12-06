#!/usr/bin/env bash
# Nightly ENCRYPTED 4CESO backup (CLAUDE.md §23 A9, §16): database + uploads + ML runs/models + .env,
# copied to a second location. Keeps 14 days locally.
#   install: sudo cp deploy/backup.sh /usr/local/bin/4ceso-backup && sudo chmod 700 /usr/local/bin/4ceso-backup
#   cron (root): 30 2 * * * /usr/local/bin/4ceso-backup >> /var/log/4ceso-backup.log 2>&1
#   restore / restore test: deploy/restore.sh (see DEPLOYMENT.md §7)
#
# Settings: /etc/4ceso/backup.env (optional) or environment variables
#   BACKUP_PASSPHRASE_FILE  default /etc/4ceso/backup.pass  (chmod 600; keep a copy OFF the server, e.g. in a
#                           password manager: without it no backup can be decrypted)
#   BACKUP_REMOTE           second location: rclone remote "rclone:<remote>:<folder>" (e.g. OneDrive/Google Drive)
#                           or an rsync target "user@host:/path". Unset = local only, with a WARNING in the log.
#   BACKUP_KEEP_DAYS        default 14
set -euo pipefail
umask 077

[[ -f /etc/4ceso/backup.env ]] && source /etc/4ceso/backup.env
APP="${APP_DIR:-/var/www/4ceso}"
DEST="${BACKUP_DIR:-/var/backups/4ceso}"
PASSFILE="${BACKUP_PASSPHRASE_FILE:-/etc/4ceso/backup.pass}"
REMOTE="${BACKUP_REMOTE:-}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
STAMP=$(date +%Y-%m-%d_%H%M)

log() { echo "$(date '+%F %T') $*"; }
[[ -r "$PASSFILE" ]] || { log "ERROR: passphrase file $PASSFILE missing (see DEPLOYMENT.md §7)"; exit 1; }

env_value() { grep -E "^$1=" "$APP/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$DEST" && chmod 700 "$DEST"

# database (credentials passed through a temporary option file, not the command line)
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" "$(env_value DB_HOST)" > "$WORK/my.cnf"
mysqldump --defaults-extra-file="$WORK/my.cnf" --single-transaction --quick --no-tablespaces \
    --default-character-set=utf8mb4 "$(env_value DB_DATABASE)" > "$WORK/db.sql"
rm -f "$WORK/my.cnf"

# uploads (CMS photos), ML runs and deployed models, and the environment file (APP_KEY!)
tar -cf "$WORK/storage.tar" -C "$APP/storage/app" public ml 2>/dev/null || tar -cf "$WORK/storage.tar" -C "$APP/storage/app" ml
cp "$APP/.env" "$WORK/env.backup"

{
    echo "4CESO backup $STAMP"
    echo "database: $(env_value DB_DATABASE)"
    for f in db.sql storage.tar env.backup; do echo "$f sha256: $(sha256sum "$WORK/$f" | cut -d' ' -f1)"; done
} > "$WORK/MANIFEST"

OUT="$DEST/4ceso-$STAMP.tar.gz.enc"
tar -C "$WORK" -cf - MANIFEST db.sql storage.tar env.backup | gzip -9 \
    | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$PASSFILE" -out "$OUT"
( cd "$DEST" && sha256sum "$(basename "$OUT")" > "$(basename "$OUT").sha256" )
chmod 600 "$OUT" "$OUT.sha256"

# second location
if [[ -z "$REMOTE" ]]; then
    log "WARNING: BACKUP_REMOTE not set — backup kept on this server only. Copy it off the server (DEPLOYMENT.md §7)."
elif [[ "$REMOTE" == rclone:* ]]; then
    rclone copy "$OUT" "${REMOTE#rclone:}" && rclone copy "$OUT.sha256" "${REMOTE#rclone:}"
    log "copied to ${REMOTE#rclone:}"
else
    rsync -a "$OUT" "$OUT.sha256" "$REMOTE/"
    log "copied to $REMOTE"
fi

find "$DEST" -maxdepth 1 -name '4ceso-*.tar.gz.enc*' -type f -mtime +"$KEEP_DAYS" -delete
# old unencrypted backups made by the previous version of this script
find "$DEST" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
log "backup ok: $OUT ($(du -h "$OUT" | cut -f1))"
