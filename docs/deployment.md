# Deployment — Hostinger VPS (Ubuntu 24.04 + Docker)

> Nothing has been deployed. No domain has been bought and no DNS changed. Every step below needs the owner's go-ahead.
> Ubuntu is the server environment only; local development stays on native Windows.

## Topology

```text
Internet ──► :80/:443  web (nginx, TLS, security headers, rate limit)
                     ├─ /api/session/* ─► frontend (Next.js session route handlers)
                     ├─ /api/*, /up ─► app (php-fpm, Laravel)   ─┬─ mysql (volume mysql-data)
                     └─ /*          ─► frontend (Next.js)       ─┘─ redis (volume redis-data)
             queue (queue:work) · scheduler (schedule:work) · certbot (renewal loop)
```

A single origin (`https://DOMAIN` with the API at `/api/v1`) avoids CORS in production. The Next.js server calls Laravel
through the internal listener `http://web:8080/api/v1`, which is never published.

Files: `infra/docker-compose.prod.yml`, `infra/nginx/prod.conf.template`, `infra/nginx/snippets/`,
`infra/docker/php/Dockerfile` (targets `prod`, `web`), `infra/docker/frontend/Dockerfile`,
`infra/scripts/backup-mysql.sh`, `infra/scripts/verify-rate-limits.sh`.

## Visitor IP and rate limiting

```text
Browser ──TCP──► web :443 ── visitor = $remote_addr (TCP peer)
                   ├─ /api/* ───────────────► php-fpm: REMOTE_ADDR = visitor; X-Forwarded-* blanked
                   └─ pages, /api/session/* ─► Next.js: X-Forwarded-For OVERWRITTEN with the visitor
                                                 │ per-request fetches send X-Forwarded-For: <visitor>
                                                 │ `use cache` fills send no visitor
                                                 ▼
                                     web :8080 (internal) ── realip: trusts X-Forwarded-For from private peers only
                                                 └─► php-fpm: REMOTE_ADDR = visitor (or Next.js for cache fills),
                                                              RAILVERSE_FRONTEND_PEER = Next.js address
```

- **nginx is the only place that decides the client address.** Laravel trusts no proxy headers (`bootstrap/app.php`).
  Every FastCGI location includes `snippets/fastcgi-strip-forwarded.conf`, so client-supplied `X-Forwarded-*`,
  `Forwarded` and `X-Real-IP` never reach PHP.
- **Public listener (443).** The visitor is the TCP peer. Requests proxied to Next.js get `X-Forwarded-For`
  *overwritten* with that address (`snippets/proxy-to-next.conf`), never appended to.
- **Next.js.**
  - `lib/visitor-ip.ts` takes the last `X-Forwarded-For` entry, validated as an IP.
  - Session route handlers and uncached server fetches (`getStationBoard`) forward it.
  - `use cache` fetches are shared by all visitors and cannot read request headers, so they send none.
- **Internal listener (8080).** It is never published, and only the Next.js server uses it. The `realip` module accepts
  `X-Forwarded-For` only from private-network peers (`set_real_ip_from 10/8, 172.16/12, 192.168/16, fc00::/7`).
  nginx also passes `RAILVERSE_FRONTEND_PEER` (the Next.js address) as a FastCGI server variable, which clients cannot
  set.
- **Laravel (`App\Http\VisitorKey`).** It keys limits on the client address. A request whose address equals
  `RAILVERSE_FRONTEND_PEER` is a cache fill and goes into one shared high-ceiling bucket.
- **Edge limits per visitor IP:**
  - `api` zone (10 r/s, burst 40) for `/api/` and `/api/session/`;
  - `pages` zone (10 r/s, burst 100) for page navigation, which also bounds how fast one visitor can cause cache fills;
  - `limit_req_status 429`.

Policies and defaults are in `api.md` ("Rate limits"). Tune them with `RAILVERSE_RATE_*` in `backend/.env.production`.

**Deployment requirements:**
1. **nginx must see real visitor addresses.** On Docker Engine for Linux, published IPv4 ports keep the source address.
   After deploying, check `docker compose ... logs web`: the first field of public requests must be public visitor IPs.
   If they show `172.x` (for example IPv6 clients going through `docker-proxy`), every visitor shares one limit. Fix it
   before launch:
   - enable IPv6 NAT in `/etc/docker/daemon.json` (`"ipv6": true, "ip6tables": true` plus an IPv6 subnet for the
     network);
   - or don't publish an `AAAA` record.
2. **A CDN or load balancer in front** (Cloudflare, a Hostinger proxy) also hides visitor addresses. Add *only that
   provider's published ranges* with `set_real_ip_from`, and its header with `real_ip_header` (e.g.
   `CF-Connecting-IP`), in the 443 server. Never trust broad ranges on the public listener.
3. **Never publish port 8080.**
4. **After every deploy,** run `sh infra/scripts/verify-rate-limits.sh <compose project> <DOMAIN>`. It starts two probe
   containers as separate visitors and checks the following:
   - attribution and spoofing;
   - per-visitor isolation;
   - the server-rendering regression;
   - health;
   - login limits;
   - 429-not-503.

   It exhausts the probes' own limits only.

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
sh infra/scripts/verify-rate-limits.sh railverse-prod "$DOMAIN"   # visitor-IP and rate-limit checks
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
- Uptime: probe `https://DOMAIN/api/v1/health` (503 only when the DB or cache is down; it is not throttled by Laravel,
  and nginx edge throttling answers 429). Keep probes under 10 requests/s per probe IP.
- Provider health: `railway_providers.failure_count` and `provider_sync_logs`.

## Production checklist

- [ ] `APP_DEBUG=false`, unique `APP_KEY`, strong DB/Redis passwords, env files `chmod 600`
- [ ] Only ports 22/80/443 open (ufw); MySQL/Redis not published
- [ ] HTTPS working, HSTS header present
- [ ] Demo provider off; live provider enabled only with verified rights
- [ ] Web push (optional): `docker compose ... exec app php artisan push:vapid-keys`, put both keys and a real
      `WEB_PUSH_SUBJECT` (`mailto:` or the site URL) in the server `.env`. Keep the keys: new keys invalidate every
      browser subscription. Push needs HTTPS in production (browsers allow plain HTTP on `localhost` only).
- [ ] Backups scheduled and a restore tested
- [ ] `/api/v1/health` monitored
- [ ] Smoke test in a browser: register, sign in, save a train, add an alert. This exercises the `/api/session/*`
      routing, which once sent these requests to Laravel and returned 404.
- [ ] `docker compose ... logs web` shows real public visitor IPs (not `172.x`); see "Visitor IP and rate limiting"
- [ ] `sh infra/scripts/verify-rate-limits.sh <project> <DOMAIN>` passes (15 checks)
- [ ] Port 8080 not published; no CDN in front, or its ranges configured with `set_real_ip_from`

## Local production rehearsal (Windows, optional)

This is how the production stack was verified on 2026-10-31 without touching the dev database. Keep the override and
env files outside the repository (for example in `%TEMP%\railverse-prodtest`):

- **`infra.env`**: `DOMAIN=localhost` plus generated MySQL and Redis passwords.
- **`backend.env`**: a copy of `backend/.env.production.example` with a new `APP_KEY`, the same passwords,
  `APP_URL` and `FRONTEND_ORIGINS` set to `https://localhost`.
- **`certs/live/localhost/{fullchain,privkey}.pem`**: a self-signed certificate.
- **`override.yml`**, which:
  - replaces `env_file` with the absolute path of `backend.env` (`env_file: !override`) for `app`, `queue` and `scheduler`;
  - publishes `web` only on `127.0.0.1:80` and `127.0.0.1:443` (`ports: !override`);
  - mounts `certs` at `/etc/letsencrypt`;
  - moves `certbot` into an unused profile.

Use absolute paths in the override, because compose resolves relative paths against `infra/`.

```powershell
docker compose -p railverse-prodtest -f infra/docker-compose.prod.yml -f $env:TEMP\railverse-prodtest\override.yml `
  --env-file $env:TEMP\railverse-prodtest\infra.env up -d --build
# then migrate / db:seed / dataset import as in section 4, using the same -p/-f/--env-file flags
# teardown (removes only the rehearsal volumes):
docker compose -p railverse-prodtest -f infra/docker-compose.prod.yml -f $env:TEMP\railverse-prodtest\override.yml `
  --env-file $env:TEMP\railverse-prodtest\infra.env down -v
```

The project name `railverse-prodtest` keeps its volumes separate from the dev stack (`railverse_*`).
