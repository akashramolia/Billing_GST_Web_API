#!/usr/bin/env bash
# Daily encrypted DB backup for Hostinger shared hosting (T-008).
# PHP's proc_open is disabled there, so spatie/laravel-backup can't run mysqldump;
# this script does the DB dump from cron instead:
#   30 1 * * * /bin/bash ~/billing_app/deploy/hostinger-backup.sh
# Restore: openssl enc -d -aes-256-cbc -pbkdf2 -pass pass:'<BACKUP_ARCHIVE_PASSWORD>' -in FILE | gunzip | mysql ...
set -euo pipefail
umask 077

APP="$HOME/billing_app"
ENV_FILE="$HOME/billing_shared/.env"
DEST="$APP/storage/app/private/billing"
LOG="$HOME/billing_shared/backup.log"

val() { grep -E "^$1=" "$ENV_FILE" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

DB_NAME="$(val DB_DATABASE)"
DB_USER="$(val DB_USERNAME)"
DB_PASS="$(val DB_PASSWORD)"
DB_HOST="$(val DB_HOST)"
export BACKUP_PASS="$(val BACKUP_ARCHIVE_PASSWORD)"
[ -n "$BACKUP_PASS" ] || { echo "$(date -Is) BACKUP_ARCHIVE_PASSWORD missing" >> "$LOG"; exit 1; }

mkdir -p "$DEST"
CNF="$(mktemp)"
trap 'rm -f "$CNF"' EXIT
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$DB_USER" "$DB_PASS" "${DB_HOST:-127.0.0.1}" > "$CNF"

OUT="$DEST/db-$(date +%Y-%m-%d-%H%M).sql.gz.enc"
mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --routines --no-tablespaces "$DB_NAME" \
  | gzip -9 | openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:BACKUP_PASS -out "$OUT"

# Retention: daily dumps 30 days, weekly file archives (spatie, Sundays) 90 days.
find "$DEST" -name 'db-*.sql.gz.enc' -mtime +30 -delete
find "$DEST" -name '*.zip' -mtime +90 -delete

echo "$(date -Is) ok $(basename "$OUT") $(du -h "$OUT" | cut -f1)" >> "$LOG"
