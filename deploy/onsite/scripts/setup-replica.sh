#!/bin/bash
# Run on the BACKUP PC (or the main PC for a same-box replica) after
# `docker compose --profile replica up -d`. Copies the main database into the
# replica and starts GTID replication from MAIN_DB_HOST.
set -euo pipefail
cd "$(dirname "$0")/.."
source .env
DC="docker compose --profile replica"
echo "Dumping main database from ${MAIN_DB_HOST}…"
$DC exec -T mysql-replica sh -c "mysqldump -h${MAIN_DB_HOST} -uroot -p'${DB_ROOT_PASSWORD}' --single-transaction --set-gtid-purged=ON --databases ${DB_DATABASE} > /backups/replica-seed.sql"
echo "Loading into replica…"
$DC exec -T mysql-replica sh -c "mysql -uroot -p'${DB_ROOT_PASSWORD}' -e 'SET GLOBAL super_read_only=OFF; STOP REPLICA; RESET REPLICA ALL; RESET BINARY LOGS AND GTIDS;' && mysql -uroot -p'${DB_ROOT_PASSWORD}' < /backups/replica-seed.sql"
$DC exec -T mysql-replica mysql -uroot -p"${DB_ROOT_PASSWORD}" -e "
  CHANGE REPLICATION SOURCE TO SOURCE_HOST='${MAIN_DB_HOST}', SOURCE_PORT=${MAIN_DB_PORT:-3306}, SOURCE_USER='repl',
    SOURCE_PASSWORD='${DB_REPL_PASSWORD}', SOURCE_AUTO_POSITION=1, GET_SOURCE_PUBLIC_KEY=1;
  START REPLICA;
  SET PERSIST read_only=ON; SET PERSIST super_read_only=ON;"
sleep 3
$DC exec -T mysql-replica mysql -uroot -p"${DB_ROOT_PASSWORD}" -e "SHOW REPLICA STATUS\G" | grep -E "Replica_IO_Running|Replica_SQL_Running:|Seconds_Behind_Source|Last_.*Error:"
