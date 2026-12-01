#!/bin/bash
# FAILOVER — run on the BACKUP PC when the main PC is dead.
# Turns the replica into a writable primary. After this, point scanners at
# the backup (Settings → Server → Use backup) or move the DNS names to this PC.
set -euo pipefail
cd "$(dirname "$0")/.."
source .env
read -r -p "Promote the replica to PRIMARY? The old main must stay OFF. Type YES: " ok
[ "$ok" = "YES" ] || exit 1
docker compose --profile replica exec -T mysql-replica mysql -uroot -p"${DB_ROOT_PASSWORD}" -e "
  STOP REPLICA; RESET REPLICA ALL;
  SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;"
docker compose --profile replica exec -T mysql-replica mysql -uroot -p"${DB_ROOT_PASSWORD}" -e "
  CREATE USER IF NOT EXISTS '${DB_USERNAME}'@'%' IDENTIFIED BY '${DB_PASSWORD}';
  GRANT ALL ON ${DB_DATABASE}.* TO '${DB_USERNAME}'@'%';"
docker compose --profile replica restart app horizon scheduler reverb
echo "Replica promoted. This PC is now the primary. Record the time in the incident log."
