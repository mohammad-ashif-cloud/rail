# RailVerse 3D — Development Roadmap

Last updated: 2026-10-31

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
2. **Live data**: `RailRadarProvider` adapter implemented, **disabled** until an API key and
   commercial terms are confirmed.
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

- Obtain RailRadar (or other) API key, verify response schema with a real payload, then enable.
- Verify running days per train (absent from the open dataset) via a licensed source.
- Replace straight-line station connections with real track geometry when a licensed source exists.
- Add Laravel Reverb for push updates once a live provider is active (polling is used until then).
- Alert delivery channels (email / web push) beyond in-app notifications.
