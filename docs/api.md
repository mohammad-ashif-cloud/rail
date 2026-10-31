# API reference — `/api/v1`

Base URL (local): `http://127.0.0.1:8080/api/v1`. JSON only. Times: ISO-8601. Timetable times are `HH:MM` IST.

**Errors** always use this shape:

```json
{ "error": { "code": "validation_failed", "message": "The given data was invalid.", "details": { "q": ["…"] } } }
```

Codes: `validation_failed` (422), `not_found` (404), `unauthenticated` (401), `rate_limited` (429, with `Retry-After`),
`request_error` (4xx), `server_error` (5xx, generic message).

**Rate limits** (per IP, or per user when authenticated): general 120/min; search 60/min; live 30/min;
auth 10/min per IP and 5/min per email+IP.

## Health

`GET /health` → `200 {status:"ok", checks:{database, cache}}`, or `503 {status:"degraded"}` when a check fails.

## Radar

| Endpoint | Description |
|---|---|
| `GET /radar/overview` | Real DB counts (stations, mapped stations, trains, timetable points), tracked journeys per location type, provider status, dataset provenance |
| `GET /radar/trains?type=&limit=` | Provider-backed positions reported within the radar window (default 180 min). `meta.has_demo_data` flags demo rows. Timetable guesses are never included. |
| `GET /radar/network` | Compact globe network: `stations: [code, name, lat, lng][]`, `station_traffic`, `edges: [a, b, services][]` (de-duplicated consecutive timetable points, straight segments) |

## Trains

| Endpoint | Description |
|---|---|
| `GET /trains/search?q=&type=&per_page=&page=` | `q` 2–60 chars (letters, digits, spaces, basic punctuation). Exact number first, then number prefix, then name prefix. Paginated. |
| `GET /trains/types` | Train types present in the data |
| `GET /trains/{number}` | Train summary |
| `GET /trains/{number}/route` | `train`, `stops[]` (with `is_halt`), `geometry` (GeoJSON LineString) |
| `GET /trains/{number}/live?date=YYYY-MM-DD` | Journey status; `date` within today − 4 … today + 1 (IST) |

Live response (`data`):

```json
{
  "train_number": "12951", "journey_date": "2026-10-31", "running_status": "running",
  "location": { "type": "scheduled", "label": "Timetable projection", "latitude": 20.67, "longitude": 72.94 },
  "delay_minutes": null, "speed_kmh": null,
  "last_station": { "code": "BL", "name": "VALSAD" },
  "next_station": { "code": "DGI", "name": "DUNGRI", "scheduled_arrival": "2026-10-31T18:58:00+05:30", "expected_arrival": null },
  "progress_percent": 21.4,
  "provider": null,
  "last_reported_at": null,
  "freshness": { "state": "not_applicable", "age_seconds": null },
  "running_days_verified": false,
  "notes": ["No live provider data is available for this journey.", "…"]
}
```

`location.type`: `reported` (from a verified provider), `estimated` (timetable shifted by a reported delay),
`scheduled` (timetable, assumes on-time running), `unknown`. `freshness.state`: `fresh` (≤ 5 min), `stale` (≤ 30 min),
`expired`, `not_applicable` (timetable), `unknown`.

## Stations

| Endpoint | Description |
|---|---|
| `GET /stations/search?q=&state=&zone=` | Exact code first, then name prefix |
| `GET /stations/{code}` | Station with `trains_calling` (halting trains only) |
| `GET /stations/{code}/live?hours=1..12&from=HH:MM` | `live: null` plus the `scheduled` timetable board for the window. `meta.live_available=false` until a licensed station-board provider exists. Pass-through trains are excluded. |

## Routes

| Endpoint | Description |
|---|---|
| `GET /routes/between?from=CODE&to=CODE` | Direct trains that halt at both stations in that order: departs, arrives, day difference, duration, halts between |
| `GET /routes/{trainNumber}` | Route identified by its train: stops plus geometry |

## Auth (Sanctum bearer tokens)

| Endpoint | Description |
|---|---|
| `POST /auth/register` `{name,email,password}` | Password ≥ 10 characters with letters and numbers. `201 {user, token, expires_at}` (30-day token) |
| `POST /auth/login` `{email,password}` | `{user, token, expires_at}` |
| `POST /auth/logout` | Revokes the current token (204) |
| `GET /auth/me` | Current user |

The web frontend never exposes the token to JavaScript: `/api/session/*` route handlers store it in an httpOnly cookie.

## User features (auth required)

| Endpoint | Description |
|---|---|
| `GET /me/saved-trains` · `POST {train_number,label?}` · `DELETE /me/saved-trains/{number}` | Saved trains |
| `GET /me/alerts` · `POST {train_number, alert_type, threshold_minutes \| station_code}` · `DELETE /me/alerts/{id}` | Alerts (max 50 per user) |
| `GET /me/notifications` | Latest 50 notifications |

Alerts fire only from `reported`/`estimated` provider observations, with a 3-hour cooldown per alert.
