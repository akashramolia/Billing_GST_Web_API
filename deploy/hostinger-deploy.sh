#!/bin/bash
# Pull-based deploy for Hostinger shared hosting (T-005).
# Cron runs this every 2 minutes. It deploys only when the tracked branch has a new commit.
#   App checkout:  ~/billing_app            (outside public_html)
#   Shared .env:   ~/billing_shared/.env    (never in git)
#   Web entry:     ~/domains/aristo.org.in/public_html/billing -> ~/billing_app/public (symlink)
#   Branch:        ~/billing_shared/branch  (default: main)
set -euo pipefail

APP="$HOME/billing_app"
SHARED="$HOME/billing_shared"
WEB="$HOME/domains/aristo.org.in/public_html/billing"
REPO="https://github.com/akashramolia/Billing_GST_Web_API.git"
LOG="$SHARED/deploy.log"
BRANCH="$(cat "$SHARED/branch" 2>/dev/null || echo main)"

exec 9>"$SHARED/deploy.lock"
flock -n 9 || exit 0

if [ ! -d "$APP/.git" ]; then
  git clone -q --branch "$BRANCH" "$REPO" "$APP"
  FORCE=1
fi
cd "$APP"
git fetch -q origin "$BRANCH"
NEW="$(git rev-parse "origin/$BRANCH")"
CUR="$(cat "$SHARED/deployed_sha" 2>/dev/null || echo none)"

# Re-create the web entry if a main-site deploy removed it (T-011).
if [ ! -L "$WEB" ]; then ln -sfn "$APP/public" "$WEB"; fi

if [ "$NEW" = "$CUR" ] && [ -z "${FORCE:-}" ]; then exit 0; fi

{
  echo "=== $(date -Is) deploying $BRANCH $NEW (was $CUR)"
  git checkout -q -f -B "$BRANCH" "origin/$BRANCH"
  git reset -q --hard "origin/$BRANCH"
  ln -sfn "$SHARED/.env" "$APP/.env"
  mkdir -p storage/framework/{cache/data,sessions,views} storage/logs storage/app/private bootstrap/cache
  composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress 2>&1
  php artisan down --retry=15 || true
  php artisan migrate --force
  php artisan db:seed --class=Database\\Seeders\\ReferenceDataSeeder --force
  php artisan filament:assets
  php artisan optimize:clear
  php artisan optimize
  php artisan queue:restart
  php artisan up
  echo "$NEW" > "$SHARED/deployed_sha"
  echo "=== $(date -Is) done"
} >> "$LOG" 2>&1 || { php artisan up >/dev/null 2>&1 || true; echo "=== $(date -Is) FAILED" >> "$LOG"; exit 1; }
