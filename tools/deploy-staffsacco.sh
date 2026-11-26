#!/bin/bash
# Publishes the server's clone (~/repositories/Sacco, cPanel Git Version Control) to
# https://staffsacco.stmark.sc.ug. Run by .cpanel.yml on "Deploy HEAD Commit".
#
# The app is NOT built on the server (cPanel caps memory far below what the build needs). It is
# built on a developer's machine with `npm run build` in frontend/, which writes frontend/dist-live
# and its source fingerprint; that folder is committed. This script refuses to publish a build
# that is older than the code, so a forgotten rebuild can never put an old screen live.
#
# Never touches the server-only files: backend/.env (DB login), backend/storage/ (sessions,
# photos, backups), .htaccess.server-prefix and .htaccess.cpanel-orig (the root .htaccess is
# rebuilt from those two plus the repo's). Backs up the databases before running migrations.
set -euo pipefail

REPO="$HOME/repositories/Sacco"
LIVE="$HOME/public_html/staffsacco"
BACKUPS="$HOME/private_backups"
STAMP=$(date +%Y%m%d-%H%M%S)

cd "$REPO"
echo "== Deploying $(git log -1 --format='%h %s')"

# --- The built app must match the code (same list and method as frontend/scripts/source-hash.mjs)
if [ ! -f frontend/dist-live/index.html ] || [ ! -f frontend/dist-live/source-hash.txt ]; then
    echo "!! frontend/dist-live is missing. Run 'npm run build' in frontend/, commit dist-live, push, deploy again."
    exit 1
fi
SOURCES="frontend/src frontend/public frontend/index.html frontend/package.json frontend/package-lock.json frontend/vite.config.ts frontend/tailwind.config.js frontend/postcss.config.js frontend/tsconfig.json"
LIST=$(mktemp)
# shellcheck disable=SC2086
git ls-files --cached --others --exclude-standard -- $SOURCES | LC_ALL=C sort -u > "$LIST"
NOW=$(git hash-object --stdin-paths < "$LIST" | paste -d' ' - "$LIST" | sha256sum | cut -d' ' -f1)
rm -f "$LIST"
BUILT=$(tr -d '[:space:]' < frontend/dist-live/source-hash.txt)
if [ "$NOW" != "$BUILT" ]; then
    echo "!! frontend/dist-live was built from older code than this commit."
    echo "!! Run 'npm run build' in frontend/, commit dist-live, push, and deploy again. Nothing was changed."
    exit 1
fi
echo "== The built app matches the code"

echo "== Copying files"
mkdir -p "$LIVE/backend" "$LIVE/frontend/dist"
rsync -a --delete --exclude=.env --exclude=storage/ --exclude=error_log backend/ "$LIVE/backend/"
rsync -a --delete --exclude=source-hash.txt frontend/dist-live/ "$LIVE/frontend/dist/"
chmod 600 "$LIVE/backend/.env"

# Root .htaccess = server-only rules (canonical address) + the repo's rules + cPanel's PHP handler
cat "$LIVE/.htaccess.server-prefix" "$REPO/.htaccess" "$LIVE/.htaccess.cpanel-orig" > "$LIVE/.htaccess.new"
chmod 644 "$LIVE/.htaccess.new"
mv "$LIVE/.htaccess.new" "$LIVE/.htaccess"

echo "== Backing up the databases"
mkdir -p "$BACKUPS"
env_get() { grep -E "^$1=" "$LIVE/backend/.env" | head -1 | cut -d= -f2-; }
CNF=$(mktemp)
chmod 600 "$CNF"
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$(env_get DB_USER)" "$(env_get DB_PASS)" "$(env_get DB_HOST)" > "$CNF"
for DB in "$(env_get PLATFORM_DB_NAME)" smacon_sacco_smacon; do
    mysqldump --defaults-extra-file="$CNF" --single-transaction --routines "$DB" | gzip > "$BACKUPS/staffsacco-$DB-$STAMP.sql.gz"
done
rm -f "$CNF"

echo "== Running migrations"
cd "$LIVE"
php backend/bin/migrate.php

echo "== Done: https://staffsacco.stmark.sc.ug"
