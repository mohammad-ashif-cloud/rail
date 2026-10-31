# Railway data providers

Research date: 2026-10-31. The terms below should be re-verified before any commercial launch.

## Candidates

| Source | Access | Coverage | Positions | Terms / cost | Decision |
|---|---|---|---|---|---|
| **Indian Railways NTES / CRIS** (enquiry.indianrail.gov.in, NTES app) | No public developer API was found. | Official running status for IR trains | Station-level running status; no public coordinate feed found | No published redistribution licence for third parties | **Not used.** Scraping protected services is out of scope. Official data access would need a formal agreement with CRIS. |
| **RailRadar** (railradar.in/docs) | Documented REST API, `https://api.railradar.in/v1`, `Authorization: Bearer <key>` | Claims all-India live status, timetables, GeoJSON route geometry, station boards (36 endpoints) | Live endpoint `GET /trains/{number}/live`; the coordinate fields are **not documented publicly** | Free sandbox of 100 requests/month; paid tiers not listed publicly; commercial/redistribution terms not shown in the docs. Not affiliated with Indian Railways. | **Adapter implemented, disabled.** Needs a key, confirmed display/redistribution rights and a verified response mapping. |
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
                                               60 s cache, circuit breaker (5 failures → 10 min), provider_sync_logs
```

Adding a provider: implement the contract, register it in `AppServiceProvider`, add a `railway_providers` row
(seeder), and add adapter tests with recorded fixtures (`tests/Feature/ProviderTest.php` shows the pattern).

## Location classification

| Type | When | UI label |
|---|---|---|
| `reported` | Provider returned coordinates with an observation timestamp | Reported |
| `estimated` | Provider reported a delay but no coordinates: position = timetable at (observed − delay) | Estimated (not GPS) |
| `scheduled` | Timetable only (no provider data, or the demo provider) | Timetable |
| `unknown` | No reliable position (missing coordinates, before departure, or no data) | Unknown |

Freshness applies to `reported`/`estimated`: fresh ≤ 5 min, stale ≤ 30 min, then expired (thresholds configurable
in `config/railverse.php`).

## Enabling RailRadar

1. Obtain an API key and written confirmation that showing the data on a public website is permitted.
2. Call `GET /trains/{number}/live` with the key and save a real response as a test fixture.
3. Verify or adjust the mapping in `RailRadarProvider::map()`. The fields `data.currentLocation.latitude|longitude`,
   `data.lastStation.code`, `data.nextStation.code`, `data.speedKmh` and `data.lastUpdatedAt` are **assumptions**;
   `success`, `data.trainNumber`, `data.status` and `data.delayMinutes` are documented. Confirm whether coordinates are
   observed (GPS or crowd) or interpolated by RailRadar. If interpolated, classify them as `estimated`, not `reported`.
4. Set `RAILRADAR_ENABLED=true` and `RAILRADAR_API_KEY=…` in `backend/.env`, then run `.\rv.cmd restart`.
5. Watch the quota: `railverse:tracking:sync` polls only watched trains (limit 50 per run); page views are cached for 60 s.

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
