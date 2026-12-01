#!/bin/bash
# Consistent dump of the main database into ./backups (run hourly during the event, and after).
set -euo pipefail
cd "$(dirname "$0")/.."
source .env
f="backups/kojc-ems-$(date +%Y%m%d-%H%M%S).sql.gz"
docker compose exec -T mysql sh -c "mysqldump -uroot -p'${DB_ROOT_PASSWORD}' --single-transaction --routines --set-gtid-purged=OFF ${DB_DATABASE}" | gzip > "$f"
echo "Wrote $f"
