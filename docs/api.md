# API reference — `/api/v1`

Base URL (local): `http://127.0.0.1:8080/api/v1`. JSON only. Times: ISO-8601. Timetable times are `HH:MM` IST.

**Errors** always use this shape:

```json
{ "error": { "code": "validation_failed", "message": "The given data was invalid.", "details": { "q": ["…"] } } }
```

Codes: `validation_failed` (422), `not_found` (404), `unauthenticated` (401), `rate_limited` (429, with `Retry-After`),
`request_error` (4xx), `server_error` (5xx, generic message).

## Rate limits

Throttled requests always get **429** with `Retry-After` and the `rate_limited` envelope, never 503. Responses
carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`. Each policy has its own bucket. Defaults are per minute and can
be overridden with the env vars in `config/railverse.php` (`RAILVERSE_RATE_*`).

| Policy | Applies to | Limit | Keyed by |
|---|---|---|---|
| `api` (public read) | every `/api/v1` route except health | 240 | visitor |
| `search` | `trains/search`, `stations/search`, `routes/between` (also counts towards `api`) | 90 | visitor |
| `live` | `trains/{number}/live` (provider calls) | 30 | visitor |
| `cells` | `cell-locations*` (instead of `api`; map panning refetches) | 120 | visitor |
| `auth` | `auth/register`, `auth/login` | 10 per visitor, plus 5 per account and visitor | visitor / email + visitor |
| `user` | `auth/me`, `auth/logout`, all `/me/*` (applied after authentication) | 120 | user id |
| cache fill | Next.js server fetches without a visitor (`use cache`), for `api`/`search`/`live` | 3000, shared | one shared key |
| health | `GET /health` | not throttled by Laravel (nginx edge limit only) | — |

**Visitor** means the verified client IP. Laravel trusts no proxy headers. nginx sets the client address: on the
public listener it is the TCP peer, and client-supplied `X-Forwarded-*` headers are discarded. On the internal
listener used only by the Next.js server, it is the visitor IP that Next.js received from the public listener. A
spoofed `X-Forwarded-For` therefore never changes a bucket. Details: `deployment.md`, "Visitor IP and rate limiting".

Reasoning:
- **Public read at 240/min.** It leaves room for normal browsing: radar polling (about 4 requests per 30 s), journey
  polling (1 per 60 s) and server-rendered pages (1–2 uncached API calls each). It also leaves room for several people
  behind one carrier-grade-NAT address, which is common on Indian mobile networks.
- **Search at 90/min.** Search costs more (LIKE queries). The header search sends one debounced request per pause in
  typing.
- **Live at 30/min.** It may call a paid external provider.
- **Auth stays strict** against brute force. Rejected attempts are not counted again, so an attacker cannot extend
  their own lockout.
- **User features are per user,** so people sharing an IP don't affect each other's saved trains or alerts.
- **Cache fills** populate the frontend's cache for everyone and have no single visitor. Their volume is bounded by the
  per-visitor page limit at the nginx edge (10 pages/s, burst 100). The shared ceiling only protects the database.
- **Public railway data is cached** to reduce repeated requests:
  - Next.js caches timetable, train, station and search data (`use cache`, `cacheLife('minutes')`);
  - Laravel caches radar counts (5 min), the globe network (1 day) and train types (1 h).

## Health

`GET /health` → `200 {status:"ok", checks:{database, cache}}`, or `503 {status:"degraded"}` when a check fails. It is
not subject to Laravel rate limits, so monitors are never throttled by visitor traffic; a 503 always means a failing
check.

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

### Passenger-shared positions

`GET /trains/{number}/cells`: mobile network cells learned along this train's route (from accepted passenger points),
for the Android app's offline estimate without GPS: `{data: [{radio, mcc, mnc, area, cid, latitude, longitude,
range_km, samples}], meta: {count}}`, cached 1 h. See `docs/crowd-positions.md` "Mobile network cells".

`POST /trains/{number}/crowd-samples {date, token, latitude, longitude, accuracy, speed?, recorded_at (epoch ms), simulated?, cells? (≤ 12 × {radio: gsm|wcdma|lte|nr, mcc, mnc, area, cid}; Android app)}`
(`throttle:crowd`, anonymous): one GPS fix a passenger chose to share. Always `202` with `{accepted, reason}`; reasons
and checks in `docs/crowd-positions.md`. Live status `location` may then carry `basis: "passengers"`,
`contributors` and `reported_at`; radar rows carry `position_basis`, `passenger_count` and `position_reported_at`.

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
| `POST /auth/register` `{name,email,password,adult}` | Password ≥ 10 characters with letters and numbers; `adult` must be accepted (18 or older; its time is stored). `201 {user, token, expires_at}` (30-day token) |
| `POST /auth/login` `{email,password}` | `{user, token, expires_at}` |
| `POST /auth/logout` | Revokes the current token (204) |
| `GET /auth/me` | Current user |
| `POST /auth/delete-account` `{password}` | Deletes the account and everything linked to it: saved trains, alerts, notifications, push subscriptions, tokens, password-reset tokens (204). Wrong password: 422. Also limited by `throttle:auth`. Website: `POST /api/session/delete-account` (also clears the session cookie) |

The web frontend never exposes the token to JavaScript: `/api/session/*` route handlers store it in an httpOnly cookie.

## User features (auth required)

| Endpoint | Description |
|---|---|
| `GET /me/saved-trains` · `POST {train_number,label?}` · `DELETE /me/saved-trains/{number}` | Saved trains |
| `GET /me/alerts` · `POST {train_number, alert_type, threshold_minutes \| station_code}` · `DELETE /me/alerts/{id}` | Alerts (max 50 per user); `alert_type` is `delay_exceeds`, `approaching_station` or `cancelled` |
| `GET /me/notifications` | Latest 50 notifications |
| `GET /me/push-subscriptions` | `{enabled, subscriptions}` for the signed-in user |
| `POST /me/push-subscriptions {endpoint, keys{p256dh,auth}, content_encoding?}` | Store this browser's push subscription (HTTPS endpoints only; max 10 per user; 503 when push is not configured) |
| `POST /me/push-subscriptions/remove {endpoint}` | Remove one (POST because the session proxy forwards bodies on POST only) |
| `POST /me/push-subscriptions/test` | Send a labelled test notification (no railway data) |

Public: `GET /push/config` → `{enabled, public_key}` (the VAPID public key browsers subscribe with).

Alerts fire only from `reported`/`estimated` provider observations or a provider-reported cancellation, never from
timetable projections or demo data. Cooldown: 3 hours per alert, 24 hours for cancellations. Every alert is stored
in-app; with push configured it is also sent to the user's subscribed browsers (`TrainAlertNotification::toWebPush`:
title, the provider-based message, a `/trains/{n}` link and the observation time). Subscriptions the push service
reports as gone (404/410) are deleted.

## Cell locations

Static, estimated mobile cell locations imported from OpenCelliD exports (CC BY-SA 4.0, attribution in every
response): `GET /cell-locations`, `/nearby`, `/{id}`, `/statistics`, `/operators`, `/technologies`, `/coverage`, plus
admin-only `GET /admin/cell-imports`. Full reference: [opencellid-api.md](opencellid-api.md).
