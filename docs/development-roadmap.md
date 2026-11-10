# RailVerse 3D — Development Roadmap

Last updated: 2026-11-01

## Guiding constraints

- **Native Windows development.** PowerShell + Docker Desktop. No WSL/Ubuntu tooling locally.
- **Data integrity first.** Every position carries a classification (`reported`, `estimated`,
  `scheduled`, `unknown`), a provider, and a timestamp. Nothing is invented.
- **Modular monolith.** One Laravel API (`/api/v1`) + one Next.js frontend.
- **Provider abstraction.** Live data sources plug in behind `RailwayDataProvider`; unavailable
  providers stay disabled.

## Verified versions (2026-10-31)

| Component | Version | Notes |
|---|---|---|
| Laravel | 13.39 (`laravel/laravel` 13.11 skeleton) | requires PHP ^8.3 |
| PHP | 8.4 (local `D:\php84\bin`, container `php:8.4-fpm-alpine`) | |
| Next.js | 16.4.3 (App Router, Cache Components, Turbopack) | Node ≥ 20.9 |
| React | 19.3 | |
| Three.js / R3F / Drei | 0.187 / 9.8 / 10.7 | |
| Bootstrap | 5.3.8 | no Tailwind |
| MySQL | 8.4 LTS | |
| Redis | 7 | |

## Data foundation decision

No free, licensed, real-time Indian railway position feed is available without credentials.
Decisions (detailed in `railway-data-providers.md`):

1. **Reference data**: the [datameet/railways](https://github.com/datameet/railways) dataset
   (CC0, collected ≈2016). Imported by an artisan command, never committed. Labelled
   "historical open dataset" everywhere it appears.
2. **Live data**: RailRadar (Developer plan). Adapter mapped to the real response and tested; enabled in
   development, **disabled in production** until display/redistribution terms are confirmed.
3. **Timetable projection**: positions derived from timetable data are classified `scheduled`
   and never shown as live.
4. **Demo provider**: local development only, banner-labelled, never active in production.

## Milestones

| # | Milestone | Status |
|---|---|---|
| 1 | Environment & foundation: monorepo, git, Laravel 13, Next 16, Docker (nginx/php-fpm/mysql/redis/queue/scheduler), health API, PowerShell scripts | done — stack verified running |
| 2 | Frontend foundation: design system, app shell, navigation, global search, loading/empty/error states, API client | done |
| 3 | 3D globe: India-focused globe, land + India boundary, station points, network segments, train markers, selection, camera transitions, WebGL fallback | done — verified in real headed Chrome (hardware WebGL, desktop + mobile) and with WebGL disabled (2D fallback), 2026-10-31 |
| 4 | Railway backend: schema, models, services, endpoints, dataset importer, tests | done — 8,966 stations / 5,140 trains / 406,320 timetable points imported |
| 5 | Providers: research, abstraction, RailRadar adapter (disabled), demo provider, sync logs, caching, freshness, classification | done — live adapter awaits credentials and mapping verification |
| 6 | Tracking & user features: train detail, station boards, route explorer, journey progress, auth, saved trains, alerts | done — alerts only fire once a live provider exists |
| 7 | Quality & deployment: tests, security, performance, SEO, production Docker, Hostinger VPS guide | done — production images build and the full production stack was verified locally (2026-10-31, see production-readiness-report.md: Conditionally Ready); nothing deployed |

## Decisions made during implementation

- **Pass-through timing points** (`halt_minutes = 0`, 70% of dataset rows) are kept: they make network lines and
  timetable interpolation follow real lines. Passenger-facing lists use halts only.
- **vendor/ in a Docker volume**: Windows bind-mount reads made each request take about 3 s; with the volume, warm requests take 0.1–0.3 s.
- **Self-hosted fonts** (`@fontsource-variable`) instead of `next/font/google`: no build-time network dependency
  and no third-party font request.
- **Single production origin** (`/api/v1` behind the same domain): no CORS in production; the Next.js server
  uses an internal nginx listener.
- **Auth token in an httpOnly cookie** set by Next.js route handlers; the browser never sees the bearer token.
- **Polling, not WebSockets** (30 s radar, 60 s journey) until a live provider exists; Reverb is deferred.

## Next steps (post-foundation)

- Done (release candidate): per-visitor rate limits with verified client IPs. Server-rendered requests no longer share
  one bucket (production-readiness-report.md §7.5). On the VPS, confirm that real visitor IPs reach nginx and run
  `infra/scripts/verify-rate-limits.sh`.

### RailRadar integration (provider chosen 2026-11-01; RailKit evaluated and rejected)

Developer plan active from 2026-11-01 (30,000 requests/month, 30/min, confirmed by the API's rate-limit headers).
Details in `railway-data-providers.md` (RailRadar).

Done 2026-11-01:

- Key hygiene: the example env files hold no key; the real key is only in `backend/.env`.
- `RailRadarProvider::map()` matches the real response (checked with one call on a running train, 12626): hyphenated
  statuses, `currentLocation`, `nextHalt`, `delayMinutes`, `distanceFromOriginKm`, route km markers. **The paid plan
  also returns no coordinates.**
- Classification: `trackingMode: none` / not started = prediction, not stored (except cancellations); `predicted`
  stops are ignored; tracked trains get an `estimated` position interpolated by distance between stations we have
  coordinates for; every RailRadar status carries a crowdsourced-data note.
- Quota protection: 4 min cache, daily budget (900) with fallback to timetable, sync every 15 min only for trains that
  may be running today and within half the budget, 429/quota back-off.
- Tests: fixture mapping, classification, at-station, budget, 429 and quota pauses, interpolation, sync filtering
  (backend 80 tests).

Still open:

1. **Before going public:** read `railradar.in/terms` for public display and redistribution rights. Since
   2026-11-05 the website and app do not name the provider to users (owner decision): pages show the kind of data
   (reported / estimated / timetable / DEMO) and neutral notices. If the terms require attribution, it has to be
   added back. Provider keys (`railradar`) remain in API payloads as internal identifiers. Only then set `RAILRADAR_ENABLED=true` in production.
2. Update the readiness report and the About page (it still says the adapter is disabled) when enabling.
3. Journeys that started yesterday (multi-day trains) are only fetched on demand, not by `tracking:sync`.
4. Plan: move to **Growth** (₹2,999; 100,000/month) when usage regularly passes about 1,000 calls/day. Renewal is
   manual every month; an expired plan drops to the free 100/month (the adapter then pauses on 429).
- Verify running days per train (absent from the open dataset) via a licensed source.
- Replace straight-line station connections with real track geometry when a licensed source exists.
- Add Laravel Reverb for push updates once a live provider is active (polling is used until then).
- Alert delivery channels (email / web push) beyond in-app notifications.

### On-board offline tracking (planned 2026-11-05)

Goal: a passenger can follow their own journey with no mobile data. The phone's GPS works offline; the route,
timetable and last provider status are downloaded before the trip and everything is computed on the device.

Data rules: the phone's GPS fix is the user's own position (`reported`, provider `device-gps`) and is labelled
"Your phone's GPS", never "train live status". Anything derived from it (time to the next halt) is a labelled
estimate, never `expected_arrival`. Without a fix, the timetable fallback is labelled `scheduled`.

- [x] **Phase 1 — PWA + offline journey pack + on-device GPS tracking** (done 2026-11-05 except offline map tiles)
  - Code: `src/lib/onboard/` (route maths, pack, IndexedDB), `components/onboard/`, `app/onboard`, `public/sw.js`.
    The service worker is registered in production builds only (`NEXT_PUBLIC_ENABLE_SW=true` to try it in dev) and
    caches only `/onboard` and static assets; railway data pages are never served from cache.
  - Known limits: GPS only while the page is visible (screen wake lock helps); the On-board page has no map yet.
  - [x] Web app manifest and icons (installable app)
  - [x] Service worker: app shell, static assets, offline fallback page
  - [x] "Save for offline" on the train page: stops, route line (track geometry when available), last status → IndexedDB
  - [x] `/onboard` page that works offline: saved journeys, GPS tracking, snap to the route, previous/next halt,
        km to next halt, speed, timetable fallback, screen wake lock
  - [x] Permissions-Policy allows geolocation for our own origin
  - [ ] Offline route map tiles (PMTiles extract along the route; ties in with self-hosting tiles)
- [x] **Phase 2 — alerts** (done 2026-11-05 except platform change)
  - [x] Destination alarm on /onboard, offline: rings N km before the stop by the phone's GPS; timetable backup
        (N min before the scheduled arrival) only when there has been no GPS fix for 5 minutes. Sound, vibration and
        a system notification; the ring state is saved in the journey pack. Code: `lib/onboard/alarm.ts`,
        `components/onboard/DestinationAlarmCard.tsx`.
  - [x] Web push for alerts (VAPID, `minishlink/web-push`): delay, approaching station and the new provider-reported
        **cancellation** alert. Toggle and test button on My trains. Verified end to end with a real Chrome/FCM
        subscription. See api.md "User features"; keys via `php artisan push:vapid-keys`.
  - [ ] Platform change alert: needs a per-journey platform observed by a provider. The platform we have comes from
        RailRadar's timetable (`/trains/{n}/schedule`), not a live observation, so a "change" can't be detected
        honestly yet.
  - Native Windows only: PHP's OpenSSL needs `OPENSSL_CONF=D:\php84\bin\extras\ssl\openssl.cnf` to create EC keys
    (key generation and sending). The Docker backend is unaffected.
- [ ] **Phase 3 — native Android wrapper (Capacitor)** with a foreground service for background GPS and alarms
  - [x] Capacitor 8 app in `frontend/mobile/` (bundled On-board screens, not `server.url`: see docs/android-app.md)
  - [x] Background GPS via a foreground location service; alarm notifications on a high-importance channel
  - [x] "Add a journey" in the app; native HTTP; debug-only cleartext to the development PC; icons
  - [x] `.\rv.cmd android-apk` / `android-install` (portable JDK 21 at `D:\jdk21`); build setup removed 2026-11-10, see docs/android-app.md
  - [x] Emulator test (2026-11-05): background GPS, screen-off alarm, offline cold start; see docs/android-app.md
  - [x] On-board station list: optional "stations passed without stopping" toggle and "Passing X (no stop)"
  - [ ] Real phone test (long journey, battery optimisation on Xiaomi/Samsung/Oppo/Vivo)
  - [ ] Release: application id confirmation, keystore, Play listing and background-location declaration
- [x] **Phase 4 — crowdsourced positions (opt-in)** (2026-11-05; docs/crowd-positions.md)
  - [x] Anyone, anonymously; per-journey opt-in switch with disclosure; HMAC'd random token; no IP/account stored
  - [x] Checks: route, timetable (not >60 min early), accuracy, freshness, per-phone speed and rate, mock locations
  - [x] Median of phones in the last 5 min; shown as `reported` with `basis: passengers` and the phone count
  - [x] Raw points deleted after 1 hour; About page "Sharing your position"
  - [ ] Nearby trains: use passenger positions too (currently live status and radar only)
  - [ ] Privacy policy page / legal review before launch (location is personal data under India's DPDP Act)
- [ ] Open question: RailRadar terms for storing track geometry / status on the device (OSM geometry with ODbL
      attribution as the fallback)

Other ideas from the same review: share-my-journey link, Hindi/regional languages and an accessibility pass,
punctuality history charts, fuzzy search with renamed stations, journey planner with connections.
