#!/bin/sh
# Prepares a container on every start: storage folders, the app key, the SQLite file and the database.
set -eu
cd /app

mkdir -p storage/app storage/database storage/logs \
         storage/framework/cache/data storage/framework/sessions storage/framework/views

# The app key encrypts sessions and two-factor secrets. Without one in the environment, make one on the
# first start and keep it in the storage volume (losing it signs everyone out and breaks their 2FA).
if [ -z "${APP_KEY:-}" ]; then
  if [ ! -s storage/app/.app_key ]; then
    php -r 'echo "base64:".base64_encode(random_bytes(32));' > storage/app/.app_key
    chmod 600 storage/app/.app_key
  fi
  APP_KEY="$(cat storage/app/.app_key)"
  export APP_KEY
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
  DB_DATABASE="${DB_DATABASE:-/app/storage/database/office.sqlite}"
  export DB_DATABASE
  [ -f "$DB_DATABASE" ] || touch "$DB_DATABASE"
fi

php artisan config:cache >/dev/null
php artisan route:cache >/dev/null
php artisan view:cache >/dev/null

# Only the web container migrates; the scheduler waits until it is healthy.
if [ "${1:-}" = "frankenphp" ]; then
  php artisan migrate --force --no-interaction
fi

exec "$@"
