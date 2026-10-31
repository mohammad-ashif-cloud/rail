# Architecture

## Overview

```text
Browser ──► Next.js 16 (frontend/)                         ┌── MySQL 8.4 (reference + tracking data)
            ├─ server components ──► Laravel API /api/v1 ──┼── Redis 7 (cache, queue, sessions, rate limits)
            ├─ client islands (globe, polling, search) ───►│
            └─ /api/session/* route handlers (httpOnly     └── Queue worker + scheduler (same image)
               token cookie) ──► Laravel /auth, /me              │
                                                                 └──► Railway data providers (RailRadar adapter, demo)
```

A **modular monolith**: one Laravel application, one Next.js application. No microservices.

## Backend (`backend/app`)

| Module | Responsibility |
|---|---|
| `Domain/Railway` | Shared enums (`LocationType`, `RunningStatus`, `Freshness`, `AlertType`) and support (`RailwayClock` for IST↔UTC, `Geo`) |
| `Domain/Stations` | `Station` model, search, timetable boards |
| `Domain/Trains` | `Train` model, search, route loading |
| `Domain/Routes` | `TrainRoute` (timetable points), trains-between, route geometry |
| `Domain/Tracking` | `TimetableProjector`, `JourneyRecorder`, `LiveStatusService`, `RadarService`, `FreshnessEvaluator`; journeys, live status, history |
| `Domain/Providers` | `RailwayDataProvider` contract, `ProviderLiveStatus` DTO, adapters (RailRadar, Demo), `ProviderManager` (priority, circuit breaker, cache, sync logs) |
| `Domain/Alerts` | Saved trains, alerts, `AlertEvaluator`, queued `EvaluateTrainAlerts` job, database notifications |
| `Domain/Dataset` | `DatameetImporter` for the CC0 open dataset |
| `Http` | Thin controllers (`Api/V1`), Form Requests, API Resources |

Controllers validate (Form Requests), call a service, and shape the response (Resources or arrays).
Business rules live in services. No repository layer: Eloquent plus the query builder is enough here.

### Live status resolution (`LiveStatusService::forTrain`)

1. Ask available providers (DB `is_active` **and** adapter `isConfigured()`), in priority order, skipping
   providers whose circuit breaker is open. Results are cached for 60 s.
2. A provider result is persisted by `JourneyRecorder`, which classifies it:
   - coordinates supplied → the provider's declared basis (`reported`; the demo provider declares `scheduled`)
   - delay only → timetable projection at *(observed − delay)* → `estimated`
   - neither → `unknown`
3. With no provider result, use the stored observation for that journey if one exists.
4. Otherwise return a timetable projection (`scheduled`) with explicit notes, or `unknown` without coordinates.

`expected_arrival` is only computed from a provider-reported delay. Speed is only shown when a provider reports it.

### Timetable projection (`TimetableProjector`)

Stop times (IST) plus day offsets resolve to UTC instants for the journey date. Times are forced to be monotonic,
because dataset day offsets sometimes lag a midnight crossing. At instant T the train is at a station during a
halt, or interpolated linearly between consecutive timetable points. Pass-through timing points make the path
follow the actual line closely.

### Providers

- `ProviderManager` records every call in `provider_sync_logs`, tracks `failure_count`, and opens a circuit after
  5 consecutive failures for 10 minutes.
- `railverse:tracking:sync` (every 5 minutes) fetches live status only for trains users save or alert on, to protect quotas.
- `railverse:demo:refresh` (every minute, `local` environment only) projects about 400 sample trains through the
  demo provider.

## Frontend (`frontend/src`)

- `app/`: routes. Section pages are server components. Runtime data is read inside `<Suspense>` (Cache Components).
- `lib/api/server.ts`: server fetchers. Reference data uses `'use cache'` + `cacheLife('minutes')`; boards and live data are uncached.
- `lib/api/client.ts`: Axios clients for the public API and for the session proxy.
- `components/radar/`: the 3D globe, loaded with `next/dynamic` and `ssr: false`.
  - One draw call per layer: `lineSegments` for land, India and the network (about 10.5k de-duplicated connections),
    `points` with a custom shader for about 8.7k stations, `instancedMesh` for train markers.
  - Level of detail: minor stations are hidden until the camera zooms in (shader uniform driven by camera distance).
  - `frameloop="demand"`: the GPU idles unless the camera moves or data changes.
  - WebGL feature detection plus an error boundary fall back to a 2D canvas map.
- `store/radarStore.ts`: Zustand store for radar selection, layers, filters and camera focus.
- Auth: Laravel Sanctum token kept in an **httpOnly cookie** set by Next.js route handlers
  (`/api/session/login|register|logout`). `/api/session/[...path]` proxies an allow-list of `/me` endpoints.

## Time

All timestamps are stored in UTC. Timetable times are Asia/Kolkata local times. `RailwayClock` converts between them,
and the UI formats every time in IST.

## Security

Environment-based config; `.env` files are never committed. Form Request validation with strict patterns.
Eloquent/query-builder parameter binding. Named rate limiters (`api`, `search`, `live`, `auth`, `user`) keyed by the
verified visitor IP (`App\Http\VisitorKey`) or the user id. Laravel trusts no proxy headers: nginx decides the client
address, and Next.js forwards the visitor IP on server-side calls (`lib/visitor-ip.ts`); see `api.md` "Rate limits" and
`deployment.md` "Visitor IP and rate limiting". CORS restricted to
`FRONTEND_ORIGINS`. Generic error envelopes (no stack traces when `APP_DEBUG=false`). nginx security headers, and a
CSP and security headers from Next.js. httpOnly + SameSite=Lax session cookie, plus an Origin check on mutating
session routes.
