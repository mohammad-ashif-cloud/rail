# RailVerse 3D — Production Readiness Report

Date: 2026-10-31 (updated the same evening for the release candidate) · Base commit: `0e029d8`; all fixes in §7 are in the
release-candidate commit · Host: Windows 11, Docker Desktop (Engine 29.7.2, Compose v5.4.0) · Browser: Google Chrome
156.0.8078.76 (headed, hardware GPU)

**Recommendation: Conditionally Ready** (see §13). No known code defect blocks launch. The remaining conditions are
checks that can only be done on the real VPS and domain.

---

## 1. Initial blockers

| Blocker | Status |
|---|---|
| Backend production image (`prod`, `web` targets) had never been built | **Resolved**: built from scratch with `--no-cache --pull` |
| Host network failures (TIME_WAIT / ephemeral-port exhaustion) | **Not present after the 21:23 reboot**; low-rate DNS-over-TCP still observed (§3) |
| Real-browser WebGL never tested | **Resolved**: tested in headed Chrome on an Intel Iris Xe GPU |
| Production stack never run end to end | **Resolved**: full stack run locally under an isolated project with a self-signed cert |
| Server-rendered requests shared one Laravel rate limit (found in the first pass, §8) | **Resolved** in the release candidate (§7.5) |

## 2. Root cause of the Docker build failure

**The build never failed because of a defect in the Dockerfile. It failed because the host could not download packages.**

Evidence:
- The unchanged `infra/docker/php/Dockerfile` built successfully on the first attempt once the network was healthy
  (24 s with cached base layers). It then built again with `--no-cache --pull` in about 6.5 min: PHP extension
  compile 364 s, `composer install` of 79 locked packages 10 s.
- Every network-dependent step succeeded: Docker Hub pulls, Alpine `apk`, `pecl install redis`, and Packagist/GitHub
  dist downloads.

I tested and rejected an alternative hypothesis. `backend/bootstrap/cache/packages.php` is gitignored but not
dockerignored, and it lists dev-only providers (Pail, Pao, Collision), so it enters the build context. It does no
harm: Composer's `post-autoload-dump` (`ComposerScripts::postAutoloadDump`) deletes `packages.php`/`services.php`
before `package:discover` boots Laravel, and the image contains a regenerated `packages.php` with no dev providers.
No change was made for this.

## 3. Windows network diagnostics (read-only; no settings changed)

| Item | Finding |
|---|---|
| Last boot | 2026-10-31 21:23 (after the earlier incident) |
| Dynamic port range | 49152–65535 (16,384 ports, Windows default) |
| Excluded ranges | 50000–50059 (administered) plus four 100-port Hyper-V reservations between 51173 and 52044 |
| Wi-Fi DNS servers | `192.168.1.1` and router IPv6 link-local `fe80::c22e:5fff:feb4:6c89%19` (DHCP); no DoH in use |
| UDP :53 listener | `svchost` PID 7048 = **Internet Connection Sharing (SharedAccess)**, the DNS proxy for the Hyper-V/WSL virtual switch |
| TCP sockets (10 min after boot) | 677 total; 248 TIME_WAIT, of which **184 were DNS-over-TCP to the router's IPv6 link-local :53** |
| TCP sockets (steady state, 21:31–22:15) | 130–150 total; TIME_WAIT 13–52; DNS :53 TIME_WAIT 0–33 |
| During the Docker build | DNS :53 TIME_WAIT rose from 0 to 27–33 while the build VM resolved hosts, then decayed |
| UDP lookups from the host | `Resolve-DnsName` against both router addresses succeeded over UDP in 5–30 ms and opened **no** TCP sockets |
| Top owners of non-TIME_WAIT sockets | `claude` (126 + 44), `chrome` (83), `ChatGPT` (60), VS Code, `codex`; all normal |

**Interpretation.** TIME_WAIT sockets belong to PID 0 (already closed), and each DNS-over-TCP exchange lasts
milliseconds, so 20 s of rapid polling could not capture an owning process. The evidence points at a resolver on the
host that falls back to TCP toward the router. Normal host lookups use UDP. The TCP lookups rise with Docker build
activity and come in bursts after boot. The ICS DNS proxy and Docker Desktop's host-side DNS forwarding are therefore
the likely sources, but **this is not proven**. At the earlier incident's rate (10–15k TIME_WAIT sockets for 120 s each),
the 16k dynamic ports run out. Today's rate is about two orders of magnitude lower. The reboot cleared the condition,
and nothing re-triggered it during about 45 minutes of builds, a production stack run and browser tests.

Also noted: a third-party container `diegosouzapw/omniroute` (`wizardly_newton`) runs in Docker Desktop and restarts
automatically. It is unrelated to RailVerse, so I left it alone. It is worth checking if the problem returns.

**Monitoring command (no admin needed):**

```powershell
$tw = Get-NetTCPConnection -State TimeWait; "{0} TIME_WAIT, {1} to :53" -f $tw.Count, ($tw | ? RemotePort -eq 53).Count
```

Above about 5,000 means exhaustion is approaching.

### Recommended Administrator-level changes (NOT applied; owner decision)

None is needed right now. Apply only if the problem returns. **Option 0: restart Windows** (or
`Restart-Service SharedAccess` plus a Docker Desktop restart). This is proven to clear it.

| # | Command (elevated PowerShell) | Expected effect | Risk | Rollback |
|---|---|---|---|---|
| A | `Set-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\Tcpip\Parameters' -Name TcpTimedWaitDelay -Type DWord -Value 30` then reboot | TIME_WAIT lasts 30 s instead of 120 s, so about 4× more headroom | Low; standard server tuning; late duplicate packets are theoretically possible | `Remove-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Services\Tcpip\Parameters' -Name TcpTimedWaitDelay` then reboot |
| B | `netsh int ipv4 set dynamicport tcp start=20000 num=45535` | About 2.8× more ephemeral ports | Medium; outbound sockets may take ports that apps or Hyper-V want to listen on in 20000–49151 | `netsh int ipv4 set dynamicport tcp start=49152 num=16384` |
| C | `Set-DnsClientServerAddress -InterfaceAlias 'Wi-Fi' -ServerAddresses 1.1.1.1,8.8.8.8` (optionally also IPv6 `2606:4700:4700::1111`) | Avoids the router's resolver, the likely trigger of TCP fallback | Medium; router-local hostnames and any router DNS filtering stop working; must be redone per network | `Set-DnsClientServerAddress -InterfaceAlias 'Wi-Fi' -ResetServerAddresses` |

Preferred order if it recurs: reboot, then A, then C. B only if A is insufficient.

## 4. Production build result

| Image | Size | Result |
|---|---|---|
| `railverse-backend:prod` (target `prod`) | 224 MB (52 MB compressed) | Built, verified |
| `railverse-web:prod` (target `web`, nginx 1.29) | 92.6 MB | Built, `nginx -t` OK |
| `railverse-frontend:prod` (Next.js standalone) | 339 MB | Built, healthy |

Verified inside `railverse-backend:prod`:
- PHP **8.4.27**; `composer check-platform-reqs --no-dev` passes (`php ^8.3`, lock platform `8.4.25`); Laravel 13.39.0 boots.
- Extensions: bcmath, intl, opcache, pcntl, pdo_mysql, redis, zip. OPcache `validate_timestamps=0`, `expose_php=Off`.
- Dependencies installed from `composer.lock` with `--no-dev`; pail, pao, pint, phpunit, mockery, faker and collision
  are **absent**. Optimised classmap with 5,597 classes.
- Runs as `www-data` (uid 82); `storage` and `bootstrap/cache` are writable, and application code is root-owned and read-only to it.
- `php-fpm -tt` passes (pm dynamic, max_children 16, ping `/ping`).
- **No secrets baked in**: no `.env`/`.env.production`, keys, `auth.json`, SQLite files or datasets (only
  `.env.example` and the system CA bundle).
- Optional hardening: the image still ships `tests/` (small) and the `composer` binary. Both are harmless, and removal is optional.

## 5. Docker service health (production-style stack)

How it was run: `docker compose -p railverse-prodtest -f infra/docker-compose.prod.yml -f <override> --env-file <test env>`.
The override and env files lived in a temp folder outside the repo. The project name was separate, with **fresh
volumes**, generated test secrets, ports bound to 127.0.0.1, a self-signed certificate for `localhost`, and certbot
disabled. The dev database was never touched. Following `docs/deployment.md` §4, I ran migrations and seeders, then
imported the dataset already on disk into the throwaway DB, with no download (8,966 stations, 5,140 trains, 406,320
stops in 40 s). The stack and its volumes were removed afterwards.

| Check | Result |
|---|---|
| Containers | mysql, redis, frontend, app: **healthy**; queue, scheduler, web: running (no healthcheck defined) |
| Laravel API health | `GET https://localhost/api/v1/health` returned 200 `{"status":"ok","environment":"production"}` |
| Database | Health check `database: ok` (2–25 ms); migrations and import ran |
| Redis | Health check `cache: ok`; unauthenticated `PING` returns `NOAUTH` (password enforced) |
| Queue worker | Queued `Artisan::queue('about')` was processed (`about … DONE`) |
| Scheduler | `schedule:list` shows 4 tasks; `railverse:tracking:sync` ran at 16:30 UTC |
| Nginx routing | `/` to Next.js; `/api/*` to Laravel; `/up` 200; `/.env` 403; HTTP 301 to HTTPS; internal `:8080` reachable only inside the network |
| Logs | 4 ERROR lines in total, all caused by my own test commands (a mistyped import path, a tinker closure); no application errors |
| Restart behaviour | Queue worker SIGTERM: exit 0, restarted. App FPM master quit (simulated crash): restarted and healthy. Full `compose restart`: everything back healthy within 45 s. Note: `docker kill` counts as a manual stop, so `unless-stopped` does not restart it (Docker's documented behaviour) |
| Backups | `backup-mysql.sh` dump pipeline produced a 5.8 MB gzip (gzip check OK); restore into a scratch DB took 21 s and row counts matched exactly (stations, trains, train_routes, migrations, providers) |

## 6. Browser QA results

Real **headed Google Chrome 156** driven over the DevTools protocol, with a separate temporary profile. Claude in
Chrome was not connected. WebGL 2 ran on **ANGLE / Intel Iris Xe (D3D11)**, not SwiftShader. Target: the production
build at `https://localhost`. The DEMO check used the dev frontend, because the demo provider is dev-only. Screenshots
were saved in the session scratchpad.

| Area | Desktop 1440×900 | Mobile 390×844 (touch, DPR 3) |
|---|---|---|
| Homepage + 3D globe (three.js r187, real GPU) | Pass: renders; drag-rotate and "Recentre" work | Pass: no horizontal overflow |
| Header search (suggestions) / train search (typed + Enter) | Pass | n/a |
| Train detail 12952 (timeline, SVG route map, journey status) | Pass | Pass |
| Station search + NDLS board | Pass | Pass |
| Route explorer NDLS to BCT | Pass (12952 listed) | Pass |
| Register / sign out / sign in / wrong password | **Fail, then Pass after fix §7.1** | n/a |
| Save train / My trains | **Fail, then Pass after fix §7.1** | Pass (layout) |
| Alerts: create, server validation ("selected station code is invalid") | **Fail, then Pass after fix §7.1** | n/a |
| Mobile navigation (tap open, navigate, menu closes) | n/a | Pass |
| WebGL disabled (`--disable-webgl --disable-3d-apis`) | Pass: 2D canvas map plus "WebGL is unavailable" banner | Pass |
| Empty states | Pass: "No trains match …", "No stations match …", "Station not found" | — |
| Error states | Pass: friendly "We couldn't find that" page with `noindex` | — |

Final run: **22 of 22 production checks pass, plus 2 of 2 no-WebGL checks.** Console: no JS exceptions. The
remaining messages are a `THREE.Clock` deprecation warning and expected 401/422 network responses.

Known, not fixed: unknown train/station/page URLs return **HTTP 200** with a `noindex` not-found page (streaming
rendering, already documented). Cosmetic: the train page shows two identical "Timetable" badges (location type and
freshness), and in 2D fallback the info banner still says "The globe shows…".

## 7. Defects fixed (verified, minimal changes)

### 7.1 Critical: sign-in, saved trains and alerts broken in production
- **Issue:** The Next.js session route handlers live at `/api/session/*`. Production nginx sent all of `/api/` to Laravel,
  which returned 404 for register, login, logout, `auth/me`, saved trains and alerts. Dev does not show this, because
  Next serves its own `/api` there.
- **Reproduced:** In real Chrome against the production stack, register failed with a 404 on `/api/session/register`.
- **Fix:** In `infra/nginx/prod.conf.template`, added `location /api/session/` (a longer prefix, so it wins over
  `/api/`). It proxies to Next.js with the same forwarding headers and the same `api` rate-limit zone.
- **Verified:** `/api/session/auth/me` returns 401 JSON from Next; a cross-site POST gets 403; all auth, saved-train and
  alert browser checks pass. The session cookie `rv_session` is `HttpOnly; Secure; SameSite=Lax` and not visible to
  `document.cookie`.

### 7.2 Health endpoint reported false outages under concurrency
- **Issue:** The health endpoint's cache probe wrote and read a shared key (`health:ping`). Concurrent probes overwrote
  each other, so it reported `cache: fail` and returned **503** while Redis was healthy (18 of 100 requests at 40
  concurrent). Uptime monitoring would raise false alarms.
- **Fix:** `backend/app/Http/Controllers/Api/V1/HealthController.php` now uses a per-request key and deletes it afterwards.
- **Test:** Added `test_health_cache_probe_is_not_disturbed_by_a_concurrent_probe`, which simulates a concurrent write.
  It **fails on the original code (503)** and passes on the fix. Rebuilt image: 200 of 200 probes return 200 at 40 concurrent.

### 7.3 nginx rate-limit rejections returned 503
- **Issue:** `limit_req` defaults to 503, which is indistinguishable from "DB/cache down" on `/api/v1/health` and is
  wrong for clients.
- **Fix:** `limit_req_status 429;` in `infra/nginx/prod.conf.template`. Verified that rejections now return nginx 429.

### 7.4 No healthcheck on the production `app` service
- **Fix:** In `infra/docker-compose.prod.yml`, `app` now has the same FastCGI `/ping` healthcheck the dev stack uses
  (plus `start_period`). Verified `(healthy)`, including after a simulated crash.

### 7.5 Launch blocker: visitors shared rate limits, and the visitor IP could be spoofed

**Investigation (request path: browser → nginx → Next.js → nginx :8080 → Laravel):**

| Request | Before: what Laravel used as the client address |
|---|---|
| Browser → `/api/v1/*` directly | The TCP peer. However, nginx passed the client's own `X-Forwarded-For` to PHP, and Laravel trusted all private ranges. A peer with a private address (a Docker gateway, for example) could therefore choose its own IP |
| Next.js `use cache` fetches (train, station, search, route pages) | The Next.js container. **One bucket for every visitor and crawler** |
| Next.js uncached fetches (station board) | The Next.js container. **One bucket for every visitor** |
| Next.js session handlers (auth, saved trains, alerts) | A forwarded value built with `$proxy_add_x_forwarded_for`, which *appends* to the client's header, so the client controlled the leftmost entry |

Also, `throttle:api` ran before `auth:sanctum`, so "per user" limits never resolved the user. Health checks shared the
visitor limit too.

**Fix (all trust decisions are now in nginx):**
- **nginx.**
  - Public listener: the visitor is the TCP peer. `X-Forwarded-For` towards Next.js is *overwritten*
    (`snippets/proxy-to-next.conf`, now also on `/_next/static/`), and every client-supplied forwarding header is
    blanked towards PHP (`snippets/fastcgi-strip-forwarded.conf`, prod and dev).
  - Internal listener: `realip` accepts `X-Forwarded-For` from private-network peers only, and the Next.js address
    goes to PHP as the server variable `RAILVERSE_FRONTEND_PEER`.
  - New `pages` edge zone: 10 r/s, burst 100.
- **Laravel.**
  - No trusted proxies (`bootstrap/app.php`).
  - `App\Http\VisitorKey` gives each visitor a key; cache fills go into one shared ceiling.
  - Separate, configurable policies: `api` 240, `search` 90, `live` 30, `auth` 10 per visitor plus 5 per
    account+visitor, `user` 120 per user (now after `auth:sanctum`), cache fill 3000.
  - Health is no longer throttled by Laravel.
- **Next.js.**
  - `lib/visitor-ip.ts` takes the last `X-Forwarded-For` entry, validated as an IP.
  - Session handlers and uncached server fetches forward it.
  - `use cache` fetches cannot (shared results, no request headers), so they are counted as cache fills and bounded
    per visitor by the edge `pages` zone.

This was implemented without a shared secret: the internal listener is unpublished, and the frontend marker is a
FastCGI server variable that HTTP clients cannot set. The full design is in `deployment.md`, "Visitor IP and rate
limiting"; the policy and its reasoning are in `api.md`, "Rate limits".

**Verified:**
- 18 new PHPUnit tests (12 rate-limit, 6 nginx-config guards) and 8 new Vitest tests.
- The spoofing test **fails on the old `trustProxies` config** (200 where 429 was expected) and passes now.
- End-to-end script `infra/scripts/verify-rate-limits.sh`: **15 of 15 pass** on the production stack (§10).

### 7.6 Test harness note (not an app defect)
The first two browser runs after this change failed 11 desktop steps. At the point of failure the pages had loaded in
about 100 ms with the expected content present, but `document.hidden` was `true`: the Chrome window was occluded on the
desktop, and Chrome throttles occluded windows. Adding `--disable-backgrounding-occluded-windows`,
`--disable-renderer-backgrounding` and `--disable-background-timer-throttling` to the same headed Chrome gave 24 of
24 passes. nginx logged no 429 or 5xx for the browser during the failed runs.

Changed files (all in the release-candidate commit):
- §7.1–7.4: `infra/nginx/prod.conf.template`, `infra/docker-compose.prod.yml`,
  `backend/app/Http/Controllers/Api/V1/HealthController.php`, `backend/tests/Feature/HealthAndErrorsTest.php`.
- §7.5, nginx: `infra/nginx/prod.conf.template`, `infra/nginx/default.conf`,
  `infra/nginx/snippets/{fastcgi-strip-forwarded,proxy-to-next}.conf`.
- §7.5, backend: `backend/bootstrap/app.php`, `backend/app/Http/VisitorKey.php`,
  `backend/app/Providers/AppServiceProvider.php`, `backend/config/railverse.php`, `backend/routes/api.php`,
  `backend/tests/Feature/RateLimitTest.php`, `backend/tests/Unit/NginxConfigTest.php`.
- §7.5, frontend: `frontend/src/lib/{visitor-ip,visitor-ip.test,session}.ts`, `frontend/src/lib/api/server.ts`.
- §7.5, script: `infra/scripts/verify-rate-limits.sh`.
- Docs: this report, `deployment.md`, `api.md`, `architecture.md`, `setup-windows.md`, `development-roadmap.md`,
  `README.md`.

## 8. Security review

| Item | Result |
|---|---|
| API keys in frontend bundle | None. All 38 `.next/static` files were scanned for the test DB/Redis passwords, the APP_KEY prefix, `RAILRADAR`, `API_KEY`, `DB_PASSWORD`, `web:8080` and private keys: 0 hits. The only public URLs baked in are `https://localhost[/api/v1]` |
| Secrets in Git | Only `*.example` env files are tracked; history contains placeholders only (`change-me`, `generate-…`); `infra/.env`, `backend/.env` and `frontend/.env.local` are ignored |
| Secrets in images | None (§4); `.dockerignore` excludes `**/.env*` |
| Auth cookie | `HttpOnly`, `Secure` (production), `SameSite=Lax`, path `/`; the token never reaches browser JS. Mutating session routes reject cross-origin requests (403) |
| CORS | Only `FRONTEND_ORIGINS` is echoed; a request from `https://evil.example` is not allowed; `supports_credentials=false` |
| Rate limiting | Per verified visitor (§7.5): `search` 90/min — the 91st request returns 429 with `Retry-After` and the JSON envelope; another visitor is unaffected; spoofed `X-Forwarded-For`/`X-Real-IP` ignored. nginx `api` and `pages` zones return 429, never 503 |
| Client IP trust | Laravel trusts no proxy headers; nginx strips them towards PHP and overwrites them towards Next.js; `realip` only on the unpublished internal listener, private peers only |
| Debug mode | `APP_DEBUG=false`, `about` shows Debug OFF; errors return the generic JSON envelope with no stack traces |
| Headers | HSTS, CSP, X-Frame-Options DENY, nosniff, Referrer-Policy and Permissions-Policy present. Cosmetic: Next.js and nginx both emit some of them, so they appear twice |
| Exposure | Only 80/443 are published; MySQL, Redis, FPM, Next and `:8080` are internal; Redis requires a password |

**Resolved risk (§7.5):** in the first pass, server-rendered pages called Laravel without the visitor's IP, so every
visitor and crawler shared one bucket (`api` 120/min, `search` 60/min). Now:
- each visitor has their own bucket;
- cache fills share a separate 3000/min ceiling, bounded per visitor by the nginx `pages` zone;
- limits were raised for carrier-grade-NAT users (`api` 240, `search` 90).

**Residual, deployment-specific:** the fix depends on nginx seeing real visitor addresses. Docker Engine on Linux
preserves IPv4 source addresses, but IPv6 through `docker-proxy`, or a CDN in front, would hide them.
`deployment.md` lists the check and the remedies. It cannot be verified locally: Docker Desktop NATs all host traffic,
so locally only container-to-container visitors had distinct addresses.

## 9. Data-integrity review

| Rule | Result |
|---|---|
| Historical data labelled | Footer on every page: "CC0 datameet open dataset (about 2016) and may be outdated". Train page: "Times, stops and running days may have changed". Radar: "circa 2016" |
| Demo markers labelled DEMO | Dev: "Demo data … not real positions" banner plus a DEMO pill on every tracked train (60 rendered in the list); API `is_demo=true`, `provider_key=demo` on all 174 markers |
| Demo off in production | `RAILVERSE_DEMO_PROVIDER=false`; production radar shows "No live provider", 0 tracked, no demo banner |
| No fake live tracking | Production shows "Live positions need a licensed railway data provider, and none is configured". Train page: Delay/Speed "Not reported", "Source: Timetable (no live provider data)", "not a live position" |
| Reported / estimated / scheduled distinguishable | Legend uses distinct colours; badges and descriptions per `LOCATION_LABELS` ("Not a GPS position", "Not live") |
| Provider integration disabled | `RAILRADAR_ENABLED=false`; overview shows `railradar is_configured=false`, `live_provider_available=false` |
| No invented values | Demo markers carry `delay_minutes=null`, `speed_kmh=null`, `location_type=scheduled` |

## 10. Tests executed and exact results

| Suite | Result |
|---|---|
| Backend PHPUnit (native, in-memory SQLite) before changes | 51 passed, 256 assertions |
| Backend PHPUnit after changes | **52 passed, 259 assertions** |
| New regression test on the original controller | Failed as expected (503 ≠ 200) |
| Pint `--test` | Passed |
| Frontend ESLint / `tsc --noEmit` / Vitest | Pass / pass / 16 of 16 passed |
| Docker builds: backend prod (cached), backend prod (`--no-cache --pull`), web, frontend | All exit 0 |
| Production stack checks (§5) | All pass |
| Real-Chrome QA (§6) | 22 of 22 plus 2 of 2 pass after fixes (first run: 5 failures, all caused by §7.1) |
| Health concurrency (100 requests at 40 concurrent) | Before: 82 × 200 / 18 × 503. After: 100 × 200 (two rounds) |
| Backup to restore | Row counts identical |

**Release-candidate run (after §7.5):**

| Suite | Result |
|---|---|
| Backend PHPUnit (native, in-memory SQLite) | **70 passed, 389 assertions** (52 previous + 12 `RateLimitTest` + 6 `NginxConfigTest`) |
| Spoofing test against the old `trustProxies` config | Failed as expected (200 ≠ 429) |
| Pint | Passed |
| Frontend Vitest / ESLint / `tsc --noEmit` | **24 of 24 passed** (16 + 8 new) / pass / pass |
| Docker build of all four images (backend prod, web, frontend) and `nginx -t` | Exit 0 / syntax OK |
| Production stack | All containers up; app, frontend, mysql and redis healthy; health `ok`; queue job processed; scheduler ran `tracking:sync`; Redis rejects unauthenticated access |
| `verify-rate-limits.sh` (production defaults, two probe visitors) | **15 of 15 passed**: SSR attributed to the real visitor, spoof ignored; A limited at exactly 90 searches then 429, B unaffected; A's server-rendered fetch 429 while B's is 200 (regression); health 200 after exhaustion; login 429 after repeated failures; API burst 46 × 200 / 74 × 429 / 0 × 503; page burst 111 × 200 / 49 × 429 / 0 × 503 |
| Session calls seen by Laravel (internal log) | All 22 auth/me calls attributed to the browser's address, none to the Next.js container; 55 cache fills attributed to the Next.js container |
| Real-Chrome QA | **22 of 22 plus 2 of 2 no-WebGL** (see §7.6 for the occluded-window harness fix) |
| Dev stack after changes | `nginx -t` OK, reloaded; dev API health and search return 200; dev DB counts unchanged (8,966 / 5,140 / 406,320) |

## 11. Remaining blockers

No code defect is known to block launch. Remaining conditions:
1. **Owner approvals:** domain, DNS `A` record, VPS purchase and deployment (not done, by instruction).
2. **Deploy-time verification on the VPS** (cannot be done locally):
   - real visitor IPs appear in the `web` logs (the rate-limit fix depends on it);
   - `verify-rate-limits.sh` passes;
   - Let's Encrypt issuance and renewal work;
   - the browser smoke test (register, save train, alert) passes.
3. **Live data:** there is no licensed provider. The site is honest about this, but it is a timetable explorer, not
   live tracking. RailRadar remains disabled.
4. Not verified: behaviour under real production load.
5. Minor:
   - not-found pages return 200;
   - there are no healthchecks on queue, scheduler and web;
   - security headers and badges appear twice.

## 12. Hostinger deployment prerequisites

- Hostinger **VPS** (KVM, Ubuntu 24.04, at least 2 GB RAM, 4 GB preferred) with root SSH. Shared or web hosting cannot
  run this Docker stack.
- A domain plus an `A` record to the VPS IP (owner approval).
- On the server: Docker Engine and the Compose plugin; `ufw` allowing 22/80/443 only; SSH keys only.
- `infra/.env.production` and `backend/.env.production` created from the examples with strong unique secrets, a new
  `APP_KEY`, `APP_URL`/`FRONTEND_ORIGINS` = `https://DOMAIN`, and `chmod 600`.
- First certificate via certbot standalone, then `up -d --build`, migrate, seed and dataset import (`docs/deployment.md`).
- Daily `backup-mysql.sh` cron plus off-server copies; a periodic restore test.
- Uptime probe on `https://DOMAIN/api/v1/health` (now free of false 503s, and not throttled by Laravel).
- Real visitor IPs reach nginx: no IPv6 through `docker-proxy`, no CDN unless its ranges are configured, port 8080 never
  published (`deployment.md`, "Visitor IP and rate limiting").
- After deploying: run `sh infra/scripts/verify-rate-limits.sh railverse-prod <DOMAIN>` and the browser smoke test.

## 13. Final recommendation

**Conditionally Ready (release candidate).** The production images build reproducibly. The stack runs healthy,
self-recovers, and backs up and restores correctly. It passes real-browser QA on desktop, mobile and no-WebGL, and
keeps every data-integrity rule. Both launch blockers found during verification are fixed and covered by tests: broken
sign-in in production, and the shared/spoofable rate limit.

It is not marked **Ready** because the rate-limit fix depends on the VPS network passing real visitor addresses to
nginx. That, and TLS issuance on the real domain, can only be verified after the owner approves the domain, DNS and
VPS. If the checks in §12 pass on the server, the verdict becomes **Ready** with no code changes.
