#!/bin/sh
# Prepares Laravel caches on container start. Migrations run only in the
# `app` service (EMS_RUN_MIGRATIONS=1) so workers do not race each other.
set -e
cd /var/www/html
if [ "${EMS_RUN_MIGRATIONS:-0}" = "1" ]; then
  php artisan migrate --force
fi
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link 2>/dev/null || true
exec "$@"
