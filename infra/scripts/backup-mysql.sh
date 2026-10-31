#!/bin/sh
# Production (Linux VPS) MySQL backup: gzip dump into infra/backups, keep 14 days.
# Cron example (daily 02:30):  30 2 * * * /opt/railverse/infra/scripts/backup-mysql.sh >> /var/log/railverse-backup.log 2>&1
set -eu
cd "$(dirname "$0")/../.."
mkdir -p infra/backups
stamp=$(date -u +%Y%m%dT%H%M%SZ)
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec -T mysql \
  sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --quick --routines "$MYSQL_DATABASE"' \
  | gzip > "infra/backups/railverse-$stamp.sql.gz"
find infra/backups -name 'railverse-*.sql.gz' -mtime +14 -delete
echo "backup ok: infra/backups/railverse-$stamp.sql.gz"
