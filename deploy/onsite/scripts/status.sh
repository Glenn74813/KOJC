#!/bin/bash
# Quick health check: containers, replication lag, queue sizes.
cd "$(dirname "$0")/.."
source .env
docker compose --profile replica ps
echo "--- replication (backup PC) ---"
docker compose --profile replica exec -T mysql-replica mysql -uroot -p"${DB_ROOT_PASSWORD}" -e "SHOW REPLICA STATUS\G" 2>/dev/null | grep -E "Running:|Seconds_Behind|Last_.*Error:" || echo "no replica on this PC"
echo "--- check-ins ---"
docker compose exec -T mysql mysql -uroot -p"${DB_ROOT_PASSWORD}" -N -e "SELECT COUNT(*) AS checkins FROM ${DB_DATABASE}.checkin_events" 2>/dev/null || true
