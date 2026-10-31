# Deployment — Hostinger VPS (Ubuntu 24.04 + Docker)

> Nothing has been deployed. No domain has been bought and no DNS changed. Every step below needs the owner's go-ahead.
> Ubuntu is the server environment only; local development stays on native Windows.

## Topology

```text
Internet ──► :80/:443  web (nginx, TLS, security headers, rate limit)
                     ├─ /api/*, /up ─► app (php-fpm, Laravel)   ─┬─ mysql (volume mysql-data)
                     └─ /*          ─► frontend (Next.js)       ─┘─ redis (volume redis-data)
             queue (queue:work) · scheduler (schedule:work) · certbot (renewal loop)
```

A single origin (`https://DOMAIN` with the API at `/api/v1`) avoids CORS in production. The Next.js server calls Laravel
through the internal listener `http://web:8080/api/v1`, which is never published.

Files: `infra/docker-compose.prod.yml`, `infra/nginx/prod.conf.template`, `infra/docker/php/Dockerfile`
(targets `prod`, `web`), `infra/docker/frontend/Dockerfile`, `infra/scripts/backup-mysql.sh`.

## 1. Server preparation (on the VPS, as a sudo user)

```bash
sudo apt update && sudo apt -y upgrade
# Docker Engine + Compose plugin (official repository)
sudo install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg | sudo gpg --dearmor -o /etc/apt/keyrings/docker.gpg
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu noble stable" | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt update && sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo usermod -aG docker $USER   # log out and back in

# Firewall: SSH + HTTP(S) only
sudo ufw allow OpenSSH && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp && sudo ufw enable
```

Recommended: SSH keys only (`PasswordAuthentication no`), unattended-upgrades, at least 2 GB RAM (4 GB preferred,
because the dataset import peaks at about 1 GB).

## 2. Code and configuration

```bash
sudo mkdir -p /opt/railverse && sudo chown $USER /opt/railverse
git clone <your-repo-url> /opt/railverse && cd /opt/railverse
cp infra/.env.production.example infra/.env.production         # DOMAIN + strong passwords
cp backend/.env.production.example backend/.env.production     # same DB/Redis passwords, APP_URL, FRONTEND_ORIGINS
openssl rand -base64 32                                         # use as APP_KEY=base64:<value>
chmod 600 infra/.env.production backend/.env.production
```

Check that `APP_DEBUG=false`, `APP_ENV=production` and `RAILVERSE_DEMO_PROVIDER=false` are set.

## 3. DNS and TLS (requires approval: DNS change)

1. Point an `A` record for `DOMAIN` at the VPS IP.
2. Issue the first certificate before nginx starts with TLS (standalone challenge on port 80):

```bash
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production run --rm -p 80:80 \
  --entrypoint certbot certbot certonly --standalone -d "$DOMAIN" --email you@example.com --agree-tos --no-eff-email
```

The `certbot` service renews automatically (every 12 h, webroot). Reload nginx after renewals with a weekly cron:
`docker compose ... exec web nginx -s reload`.

## 4. Build and start

```bash
cd /opt/railverse
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production up -d --build
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec app php artisan migrate --force
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec app php artisan db:seed --force
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec app php artisan railverse:dataset:download
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec app php -d memory_limit=3G artisan railverse:dataset:import
curl -fsS https://$DOMAIN/api/v1/health
```

## 5. Updates

```bash
git pull
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production up -d --build
docker compose -f infra/docker-compose.prod.yml --env-file infra/.env.production exec app php artisan migrate --force
```

`app`, `queue` and `scheduler` run `php artisan optimize` on start, so config and routes are re-cached.

## 6. Backups

```bash
chmod +x infra/scripts/backup-mysql.sh
crontab -e   # 30 2 * * * /opt/railverse/infra/scripts/backup-mysql.sh >> /var/log/railverse-backup.log 2>&1
```

Dumps go to `infra/backups/` and are kept for 14 days. Copy them off the server too (for example Hostinger
snapshots or object storage). Test a restore periodically:
`gunzip -c file.sql.gz | docker compose ... exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'`.

## 7. Logs and monitoring

- Container logs: `docker compose ... logs -f web app queue scheduler` (json-file driver, rotated at 5 × 20 MB).
- Laravel: daily files in the `backend-storage` volume (`storage/logs`).
- Uptime: probe `https://DOMAIN/api/v1/health` (503 when the DB or cache is down).
- Provider health: `railway_providers.failure_count` and `provider_sync_logs`.

## Production checklist

- [ ] `APP_DEBUG=false`, unique `APP_KEY`, strong DB/Redis passwords, env files `chmod 600`
- [ ] Only ports 22/80/443 open (ufw); MySQL/Redis not published
- [ ] HTTPS working, HSTS header present
- [ ] Demo provider off; live provider enabled only with verified rights
- [ ] Backups scheduled and a restore tested
- [ ] `/api/v1/health` monitored
