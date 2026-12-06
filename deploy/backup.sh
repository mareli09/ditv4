#!/usr/bin/env bash
# Nightly 4CESO backup: database + uploaded files + trained models + .env. Keeps 14 days.
#   install: sudo cp deploy/backup.sh /usr/local/bin/4ceso-backup && sudo chmod 700 /usr/local/bin/4ceso-backup
#   cron (root): 30 2 * * * /usr/local/bin/4ceso-backup >> /var/log/4ceso-backup.log 2>&1
#   restore DB: gunzip -c db.sql.gz | mysql -u root db_4ceso
set -euo pipefail

APP=/var/www/4ceso
DEST=/var/backups/4ceso
KEEP_DAYS=14
STAMP=$(date +%Y-%m-%d_%H%M)
OUT="$DEST/$STAMP"

env_value() { grep -E "^$1=" "$APP/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

mkdir -p "$OUT"
chmod 700 "$DEST"

# database (credentials passed through a temporary option file, not the command line)
CNF=$(mktemp)
trap 'rm -f "$CNF"' EXIT
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" "$(env_value DB_HOST)" > "$CNF"
mysqldump --defaults-extra-file="$CNF" --single-transaction --no-tablespaces "$(env_value DB_DATABASE)" | gzip > "$OUT/db.sql.gz"

# uploads (CMS photos), ML runs and deployed models, and the environment file
tar -czf "$OUT/storage.tar.gz" -C "$APP/storage/app" public ml 2>/dev/null || true
cp "$APP/.env" "$OUT/env.backup"
chmod 600 "$OUT"/*

find "$DEST" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "$(date '+%F %T') backup ok: $OUT ($(du -sh "$OUT" | cut -f1))"
