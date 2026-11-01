# Railway data providers

Research date: 2026-10-31; RailRadar verified 2026-11-01. The terms below should be re-verified before any commercial launch.

## Candidates

| Source | Access | Coverage | Positions | Terms / cost | Decision |
|---|---|---|---|---|---|
| **Indian Railways NTES / CRIS** (enquiry.indianrail.gov.in, NTES app) | No public developer API was found. | Official running status for IR trains | Station-level running status; no public coordinate feed found | No published redistribution licence for third parties | **Not used.** Scraping protected services is out of scope. Official data access would need a formal agreement with CRIS. |
| **RailRadar** (railradar.in/docs) | Documented REST API, `https://api.railradar.in/v1`, `Authorization: Bearer <key>` | Claims all-India live status, timetables, GeoJSON route geometry, station boards (36 endpoints) | Live endpoint `GET /trains/{number}/live`. Verified 2026-11-01: **no coordinates**, even on the paid Developer plan; reports station, distance along the route and delay | Free 100 requests/month; Developer ₹499/month promo (normally ₹999), 30,000/month, 30/min; Growth ₹2,999 for 100,000/month. Renewal is manual. Describes its data as crowdsourced; not affiliated with Indian Railways. | **Chosen (2026-11-01). Adapter mapped and tested; disabled in production** until the terms check below. |
| **RailKit** (railkit.in) | Unofficial API plus Node SDK, `x-api-key` header | Live status (sources described as NTES and WIMT), PNR, schedules | Its own docs describe location as a provider estimate, not GPS | Plan-dependent limits; unofficial | **Not integrated.** Unofficial sourcing; would be classified `estimated` at best. |
| **Railway Engine / community APIs** (railengine.vercel.app, GitHub projects) | Free, unofficial | Varies | Varies | Unclear provenance | **Rejected** for production. |
| **datameet/railways** (GitHub) | Static JSON (stations GeoJSON, trains, schedules) | About 9k stations, 5.1k trains, 406k timetable points | Station coordinates only (no live data) | **CC0** | **Used** as reference data, labelled historical (about 2016). |
| **Natural Earth** | Static GeoJSON | World land, admin-0 (India point of view) | n/a | Public domain | **Used** for globe outlines. |

A site showing train data does **not** mean a public API exists (for example railjournal.in's map). Only documented
APIs with an explicit key are considered.

## Abstraction

```text
App\Domain\Providers\Contracts\RailwayDataProvider
  key(), displayName(), isConfigured(), isDemo(), capabilities(), liveStatus($trainNumber, $journeyDate): ?ProviderLiveStatus
App\Domain\Providers\Data\ProviderLiveStatus   normalised DTO; discards out-of-India coordinates, speeds > 200 km/h,
                                               and delays outside −180…4320 minutes
App\Domain\Providers\Services\ProviderManager  priority order, availability (DB is_active AND isConfigured),
                                               4 min cache, daily call budget, back-off on 429 (Retry-After, or
                                               6 h when the monthly quota is used up), circuit breaker
                                               (5 failures → 10 min), provider_sync_logs
  sourceNote()                                 attribution/caveat shown with the provider's data
```

Adding a provider: implement the contract, register it in `AppServiceProvider`, add a `railway_providers` row
(seeder), and add adapter tests with recorded fixtures (`tests/Feature/ProviderTest.php` shows the pattern).

## Location classification

| Type | When | UI label |
|---|---|---|
| `reported` | Provider returned coordinates with an observation timestamp | Reported |
| `estimated` | Provider reported a station but no coordinates: that station, or interpolated by reported distance between the nearest route points we have coordinates for (≤ 60 km apart). Otherwise, with a reported delay: timetable at (observed − delay) | Estimated (not GPS) |
| `scheduled` | Timetable only (no provider data, or the demo provider) | Timetable |
| `unknown` | No reliable position (missing coordinates, before departure, or no data) | Unknown |

Freshness applies to `reported`/`estimated`: fresh ≤ 5 min, stale ≤ 30 min, then expired (thresholds configurable
in `config/railverse.php`).

## RailRadar

Mapping verified against real responses on 2026-11-01 (free and Developer plans). Field reference: the class comment in
`RailRadarProvider`; fake-data fixture: `tests/Fixtures/railradar/live-running.json`.

- `trackingMode: "none"` or `status: "not-started"`: the response is RailRadar's timetable prediction. Nothing is
  stored (a cancellation is still passed on), so the page shows our own clearly-labelled timetable projection.
- Route stops with `provenance: "predicted"` carry forecast "actual" times; they are never used as observations.
- Tracked trains (`trackingMode: "real-time"`): station, delay and distance are the observation (`reported`), the
  position derived from them is `estimated`. Stations opened or renamed after 2016 (e.g. RKMP) are skipped.
- Every RailRadar status shows a note that the data is partly crowdsourced and may lag.

Quota (Developer plan, 30,000/month, 30/min; the response headers `x-ratelimit-remaining-month|min` show what is left):

- `RAILRADAR_DAILY_BUDGET` (default 900 calls per IST day). When spent, pages fall back to stored observations and
  the timetable until midnight.
- `RAILRADAR_SYNC_SHARE` (default 0.5): `railverse:tracking:sync` runs every 15 min, only for watched trains that
  may be running today, and stops at this share of the budget so visitors can still open trains.
- Live status per train is cached for 4 min (`RAILVERSE_PROVIDER_CACHE_SECONDS`).
- 429 pauses the provider for `Retry-After` (default 60 s); an exhausted monthly quota pauses it for 6 h at a time.
  Move to Growth when usage regularly passes about 1,000 calls/day.

Enabling: set `RAILRADAR_ENABLED=true` and `RAILRADAR_API_KEY=…` in `backend/.env` (or `.env.production` on the
server), then `.v.cmd restart`. **Before production:** read railradar.in/terms for public display and
redistribution rights and confirm the attribution wording.

## Demo provider

`DemoProvider` exists to exercise the pipeline in development. It returns timetable projections, declares them
`scheduled`, sets `is_demo=true`, and never returns delays or speeds. It is configured only when
`RAILVERSE_DEMO_PROVIDER=true` **and** `APP_ENV` is not `production`. The UI shows a DEMO badge and banner.

## Known dataset limitations

- Collected about 2016: train numbers, timings, stops and names may be outdated.
- **No running days**: a timetable projection may describe a train that does not run that day (`running_days_verified: false`).
- No platform numbers, so none are shown.
- No per-stop distances; route distances in the API are labelled as straight-line approximations.
- Network edges join consecutive timetable points. With pass-through points they follow lines closely, but they
  are not surveyed track geometry.
