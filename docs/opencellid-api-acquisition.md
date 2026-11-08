# OpenCelliD API area collection (Delhi/NCR)

Used while the India country export is unavailable: `railverse:opencellid:fetch-area` collects the cells the official
API returns for a region, tile by tile, into the same `cell_locations` table. It extends the export pipeline
([integration](opencellid-integration.md)); it does not replace it, and an export import later takes precedence.

> These records are **coarse**: for MCC 404–406 the API rounds coordinates to 2 decimals (about 1.1 km grid, up to
> about ±560 m from the true estimate). They are stored as returned, labelled `coarse_api_estimate`, drawn as hollow
> rings and never presented as tower sites or used to claim distance to a railway track.

## Verified contract (docs 2026-11-06, plus 3 live probe calls)

| Item | Source | Value |
|---|---|---|
| `GET https://opencellid.org/cell/getInArea` | docs | `key`, `BBOX=latmin,lonmin,latmax,lonmax`, `mcc`, `mnc`, `lac`, `radio`, `limit` (≤ 50), `offset`, `format=json` |
| `GET https://opencellid.org/cell/getInAreaSize` | docs | same filters, no limit/offset; `{"count": n}` |
| `GET https://opencellid.org/cell/get` | docs | `mcc`, `mnc`, `lac`, `cellid`, `radio` |
| Box limit | docs (errors page) | 4,000,000 m² ("BBOX too big") |
| `count` in a getInArea answer | **live probe** | the number of cells in that page (50), **not** the total; the docs point to getInAreaSize for totals |
| Result order | docs | "may change between API calls" (minutely updates) |
| Errors | docs | some with HTTP 200: `{"error": "...", "code": n}`; 1 not found (also during outages), 2 bad key (401), 3 invalid input (400), 5 server error, 7 daily limit (429) |
| Coordinates | docs | rounded to ≤ 3 decimals in getInArea, ≤ 4 in cell/get, **2 for MCC 404–406**; trailing zeros dropped |
| Fields | docs + probe | `lat, lon, mcc, mnc, lac, cellid, averageSignalStrength, range, samples, changeable, radio, rnc, cid, tac, sid, nid, bid`; **no created/updated, no unit (PSC/PCI)** |
| `samples` | docs | "positive upstream sample count when available, otherwise 1" (every probe and run record so far: 1) |
| Daily allowance | docs | 1,000 request credits per user per day |
| Rate-limit headers | probe | none |
| Density | probe | a 1.3 × 1.5 km box at Connaught Place: getInAreaSize = 1,888; paging to offset 1,870 returned 14, not 18 (the set moved) |

## Credit accounting

**Correction (2026-11-06).** The first version assumed one credit per HTTP request. The owner's dashboard for
2026-11-06 showed otherwise:

| Endpoint | Dashboard requests | Dashboard credits | Local log (incl. 3 probe calls) |
|---|---:|---:|---|
| getInArea | 12 | 288 | 14 requests, 12 of them returned cells; **288 cells returned** |
| getInAreaSize | 4 | 8 | 4 requests |

The figures fit exactly: getInArea credits = cells returned, the two empty getInArea answers appear neither as
requests nor as credits, and getInAreaSize costs 2 per request. That is **one day of evidence, not a tariff**.

RailVerse keeps four kinds of numbers apart:

| Kind | Where | Meaning |
|---|---|---|
| HTTP requests | `cell_api_requests` (one row per request, key never stored) | Known exactly |
| Estimated credits | `estimated_credits`, from `opencellid.api.credit_estimates` | Per endpoint: `per_request + per_result × results` (getInArea 0 + 1 × cells; getInAreaSize 2; cell/get 1, unverified). Failed requests: max(1, per_request). Unknown endpoints: 50 |
| Provider-reported credits | `provider_credits` | The API reports none today; stored if it ever does |
| Dashboard-confirmed credits | `cell_api_usage_reconciliations` | Totals the owner copies from the dashboard for a day |

- **Reservation:** before every request the ledger holds its worst case (`per_request + per_result × limit`, i.e. 50
  for a getInArea page) under a lock, and refuses the request if the estimated remaining budget cannot cover it. Two
  commands running at once therefore cannot together overrun it. After the answer the hold becomes the estimate. A
  hold left by a crashed process keeps counting until it leaves the 24-hour window.
- **Plan (dashboard, confirmed 2026-11-06):** "Requests 5,000 · Reset period Daily · Payment period None". The plan
  calls the unit *requests*, but the usage table charges *credits* (288 for 12 getInArea requests), so RailVerse treats
  5,000 as a **credit** limit (the cautious reading). The reset time and time zone are still not stated.
- **Budget:** `OPENCELLID_DAILY_CREDIT_LIMIT` (5,000, confirmed on the dashboard; the public docs say 1,000) minus
  `OPENCELLID_CREDIT_RESERVE` (500) = 4,500 estimated credits per **rolling 24 hours** (the provider's reset time is
  unconfirmed). The status report says "limit confirmed" only after the limit was entered from the dashboard within
  the last 7 days.
- **Reconciliation:** `railverse:opencellid:reconcile 2026-11-06 --endpoint=getInArea=12:288 --endpoint=getInAreaSize=4:8 [--daily-limit=5000] [--note=...]`
  or `POST /api/v1/admin/cell-imports/api-usage/reconciliations` (admins). It stores the dashboard totals next to the
  local figures for that UTC day and shows per endpoint: difference, credits per request, credits per result.
  Dashboard credits above the local estimate (usage outside RailVerse, or estimates too low) are added to the used
  budget. Nothing in config changes automatically; adjust `credit_estimates` by hand if reconciliations disagree.
- **Remaining credit is never exact.** It is "estimated remaining budget" everywhere.
- Rows logged before the correction were re-estimated by the migration (`credit_basis` "… (backfill)"): 230 estimated
  credits for the run; the dashboard entry adds the 66 used by the 3 earlier probe calls, giving 296 as on the dashboard.

## How a run works

```powershell
.\rv.cmd artisan railverse:opencellid:fetch-area --region=delhi-ncr --corridor-km=2 --dry-run
.\rv.cmd artisan railverse:opencellid:fetch-area --region=delhi-ncr --corridor-km=2
.\rv.cmd artisan railverse:opencellid:fetch-area --region=delhi-ncr --corridor-km=2 --resume     # next day(s)
.\rv.cmd artisan railverse:opencellid:status
```

| Option | Meaning |
|---|---|
| `--region` | Region from `config/opencellid.php` |
| `--mcc`, `--mnc`, `--radio` | Passed to the API as documented filters (a different filter set is a separate grid) |
| `--tile-size` | Tile side in km (default 1.8, max 2) |
| `--corridor-km` | Only tiles within this distance of the railway network (station-to-station connections) |
| `--max-credits` | Cap for this invocation (always also capped by the rolling budget) |
| `--resume` | Continue the paused/failed run for the same settings |
| `--force` | Start over: re-query tiles already completed for these settings |
| `--dry-run` | Plan tiles and estimate credits; no request, nothing written |

1. **Tiles.** The region box is cut into rows; each row's columns are sized at that row's widest latitude, and every
   tile's area is computed on a sphere with the WGS84 equatorial radius (an over-estimate) and must stay below
   4,000,000 m² × 0.9. Tiles are stored in `cell_api_tiles` (status, offsets, counts, credits) per region + settings.
2. **Per tile:** page 0 (≤ 50). Under 50 → done. Full → `getInAreaSize`. Over 250 → split into four quadrants (down to
   0.25 km sides) instead of deep paging. Otherwise page with `offset` until the count is reached. Each page is
   validated (same rules as the export), written, and the tile's offset and seen identities saved.
3. **Unstable results:** if fewer unique cells than counted arrive (beyond 2 % or 2 cells) the tile is split; at the
   smallest size it is marked `partial` with the gap recorded. Repeated identities are counted per tile and per run.
4. **Errors:** HTTP 429 / code 7 → stop at once, no retry; nothing is sent for an hour
   (`OPENCELLID_API_COOLDOWN_SECONDS`). Code 2 / 401 → the run fails. Code 3 → that tile fails, the run goes on.
   5xx, timeouts and code 1 on area endpoints → up to 3 attempts with 2 s / 10 s backoff (each attempt paid), then the
   tile fails and is retried by a later run (at most 3 times). Five failing tiles in a row pause the run.
5. **Budget:** before every request its worst case is held; when the estimated budget or `--max-credits` cannot cover
   it, the run is `paused` and the command says when estimated credits start to free up. `--resume` continues exactly where it stopped.

Nothing is scheduled. A daily `--resume` is the intended rhythm; add it to `routes/console.php` only with the owner's
approval of the server using this account's credits.

## What is stored

Valid cells go into `cell_locations` with `acquisition_method = area_api` (or `cell_api` from
`railverse:opencellid:lookup --store`), `coordinate_precision = coarse_api_estimate` (2 decimals; `api_rounded` for
other MCCs), `coordinate_decimals`, `source_retrieved_at`, `source_metadata` (rnc, cid, tac, sid, nid, bid as
returned). `lac` → `area_code` (LAC/TAC by radio, as for exports); `cellid` → `cell_id`. `source_created_at`,
`source_updated_at` and `unit` stay empty: the API does not return them. `averageSignalStrength = 0` is stored as empty
(not a measurement). Each run is a `cell_dataset_imports` row with `mode = api`, `acquisition_method = area_api`, the
filters, and request/credit/failure counters, so it is distinguishable from CSV imports.

### Update precedence

| Stored \ incoming | export (CSV) | area_api / cell_api |
|---|---|---|
| nothing | insert | insert |
| export | newest `updated` wins (existing rule) | **kept**; counted as unchanged/kept |
| area_api / cell_api | **replaced** (full precision, timestamps) | replaced if values differ, else only `source_retrieved_at` refreshed |

Tested in `CellAreaFetchTest`. API records never go into the passenger-learned `cell_towers` table.

## Report

`railverse:opencellid:status` and `GET /api/v1/admin/cell-imports/api-usage` (admins): requests and credits in the last
24 h and today (UTC), remaining budget, failed requests, provider-limit pause, last successful fetch, tiles
completed/partial/split/pending/failed, and cells discovered/inserted/updated/duplicate/rejected over all API runs.

## Size of the job (2026-11-06)

| Plan | Tiles (≥ requests) |
|---|---|
| Whole Delhi/NCR pilot box | 5,663 |
| Railway corridor ±2 km | 3,053 |

With the evidence-based estimate, credits ≈ **cells returned** + 2 per tile that needs a count. One probed 2 km² box at
Connaught Place held 1,888 cells (about 1,900+ credits for that box alone). The total depends on how many cells the
region holds, which is unknown until collected; at 4,500 estimated credits per day, dense central areas alone may take days. Contributor accounts get more credits; a commercial plan or the country export (when
available again) are the practical routes to full coverage.

First live run (corridor ±2 km; 15 requests, logged as 15 credits under the old assumption, about 230 by the dashboard model): 9 tiles completed, 224 cells (GSM 139, UMTS 49, LTE 34, NR 2), every one
with `samples = 1` and so labelled `low` quality.

## Licensing

API results are CC BY-SA 4.0 like the downloads ([licensing](opencellid-licensing.md)); every page, map layer and API
response that shows them carries "Cell tower data from OpenCellID, licensed under CC BY-SA 4.0." with source and
licence links.

## Audit 2026-11-06 and fixes

A dashboard screenshot (getInArea 235 requests / 4,174 credits, getInAreaSize 29 / 58) was compared with the local
log. Up to request #460 (13:38:02 UTC), plus the 3 earlier probe calls, the local log reproduces all three figures
exactly: the screenshot was taken about 30 s before the run ended (243 credits later). Empty getInArea answers (229 that
day) do not appear on the dashboard. All 4,351 returned cells were stored once. Fixes:

1. **Report:** `fetch-area` prints *This invocation* and *Run #N total* side by side, then tiles of this invocation
   and tiles of the grid by status. A resumed run starts from its saved totals; the two are never mixed.
2. **Run credits:** run #1's `api_credits` (4,194: 15 old-model credits + 4,179) was re-derived from the request log
   (4,409). Done by migration `2026_11_06_160000` via `RunCreditCorrector`, idempotent, recorded in
   `cell_data_corrections` (old value, new value, reason). Cell records were not touched.
3. **Monotonic reconciliation:** the dashboard excess counted in the budget is, per day, the **largest** excess among
   that day's active entries. A later snapshot taken before the dashboard caught up (lower than the local log) cannot
   reduce it. A wrong entry is replaced only explicitly: `reconcile ... --corrects=<id> --reason="..."` (or
   `corrects_id` + `correction_reason` in the admin API). The replaced entry stays, marked `superseded_by`.
4. **Known gaps:** tiles over 250 cells are still split before paging. A smaller tile is paged to the end (a short
   page ends it). If its unique cells fall short of the count by more than the tolerance (2 % / 2 cells) but **less than
   10 %**, it becomes `partial_with_known_gap` with `expected_count`, `unique_cells`, `gap_cells`, `gap_percent` and
   `gap_recorded_at`: stored, never marked complete, skipped by later runs, fetched again only with
   `fetch-area --refresh-gaps`. A gap of 10 % or more still splits the tile (or marks it `partial` at the smallest
   size). The migration reclassified the 5 tiles split under the old rule (gaps 3.06–8.14 %, 42 cells in total) whose
   quadrants had never been fetched, removing those 20 quadrant tiles; the size pre-split `r8c51` (278 cells) is
   unchanged. Each change is in `cell_data_corrections`.

## Tile states (since 2026-11-08)

Only one state means an independent count matched; reports never add the others to it.

| Status | Meaning | Fetched again by a normal run? |
|---|---|---|
| `completed_verified` | getInAreaSize count = unique records stored | no |
| `completed_unverified` | the first page was short (< 50), so no count was requested: complete as answered, not independently checked | no |
| `completed_with_tolerance_gap` | counted; a shortfall within the tolerance (2 % or 2 cells); `gap_cells`, `gap_percent`, `gap_recorded_at` stored | no |
| `completed_with_count_excess` | counted; more unique records than the count; every record kept, `excess_cells`, `excess_percent` stored ("Significant" at ≥ 10 %). Never split for a small excess: a smaller box cannot fix a count that is too low | no |
| `partial_with_known_gap` | counted; a shortfall above the tolerance and below 10 %; gap stored; not complete | only with `--refresh-gaps` |
| `partial` | a shortfall of 10 % or more at the smallest tile size | no |
| `split` | replaced by four quadrant tiles (count over 250, a shortfall of 10 % or more, or full pages far beyond the count) | no (its children are) |
| `pending`, `in_progress`, `failed` | waiting / interrupted / failed (retried up to 3 times) | yes |

Paging continues until a short page ends the result set, not merely until the count, so a count that is too low shows
up as an excess instead of a false exact match. It is capped at count + 250; still full pages there split the tile (or
record a significant excess at the smallest size).

Migration `2026_11_08_100000` reclassified every legacy `completed` tile from stored data (no request): on the dev
database 414 → `completed_unverified`, 20 → `completed_verified`, 3 → `completed_with_tolerance_gap` (r2c52, r5c52,
r11c12, each one cell short), one `cell_data_corrections` row each. Cells, offsets, counts and parent/child links were
not changed.

## Migration recovery (MySQL)

MySQL commits schema changes immediately, so a migration that fails half-way is not rolled back. The OpenCelliD
migrations `2026_11_06_160000` and `2026_11_08_100000` check every schema step (`hasTable` / `hasColumn`; re-applying a
column change is harmless) and their data steps only touch rows still in the old state, so after fixing the cause:

1. `.\rv.cmd artisan migrate:status`: the failed migration shows as *Pending* (it is only recorded when it finishes).
2. `.\rv.cmd migrate`: it re-runs, skips what already exists, and finishes the data step.
3. Check `cell_data_corrections` for the audit rows and the tile counts in `railverse:opencellid:status`.

Rollback (`migrate:rollback`) never drops `cell_data_corrections` while it holds rows. Rolling back `2026_11_08_100000`
writes an audit row per tile it returns to `completed`, including the excess values of the columns it removes.
Rolling back `2026_11_06_160000` does not reverse its data corrections; the audit rows hold the old values.
