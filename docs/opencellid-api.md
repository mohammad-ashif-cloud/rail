# Cell-location API — `/api/v1/cell-locations`

Stored, estimated cell locations imported from OpenCelliD exports ([integration](opencellid-integration.md)). Only
stored records are returned; nothing is fetched from OpenCelliD per request.

**Cell tower data from [OpenCellID](https://opencellid.org), licensed under
[CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).** RailVerse keeps only cells inside its pilot regions,
drops records that fail validation and adds its own quality labels. Anyone redistributing these responses must keep
this credit and the ShareAlike terms ([licensing](opencellid-licensing.md)).

Every response carries `meta.attribution` (`text`, `source_url`, `licence`, `licence_url`, `modifications`), a
`meta.notice` that these are estimated positions and not live connections, and a header
`Link: <https://opencellid.org>; rel="via", <https://creativecommons.org/licenses/by-sa/4.0/>; rel="license"`.

- **Disabled:** while `OPENCELLID_ENABLED=false` every endpoint answers `503 {"error":{"code":"cell_data_disabled",...}}`.
- **Rate limit:** policy `cells`, 120/min per visitor (`RAILVERSE_RATE_CELLS`), replacing the general `api` bucket for
  these routes; `429 rate_limited` when exceeded.
- **Caching:** `Cache-Control: public, max-age=300`; server-side cache (`OPENCELLID_CACHE_SECONDS`, default 600 s),
  invalidated as a whole when an import completes.
- **Errors:** the standard envelope (`validation_failed` 422 with `details`, `not_found` 404, ...).

## Cell object

```json
{
  "id": 123, "radio_type": "LTE", "mcc": 404, "mnc": 99,
  "operator": null,
  "area_code": 9001, "area_code_type": "TAC",
  "cell_id": 900001, "unit": 7, "unit_type": "PCI",
  "latitude": 28.6139, "longitude": 77.209, "location_basis": "estimated",
  "estimated_range_m": 1200, "sample_count": 15, "quality": "medium",
  "source": "opencellid", "region_code": "delhi-ncr",
  "source_created_at": "2024-01-01T00:00:00Z", "source_updated_at": "2026-10-30T00:00:00Z",
  "distance_km": 0.412
}
```

(Illustrative values. Never insert them anywhere.)

| Field | Meaning |
|---|---|
| `mnc` | Export column `net` (SID for CDMA) |
| `area_code` / `area_code_type` | Export column `area`: LAC (GSM/UMTS), TAC (LTE/NR/NB-IoT) or NID (CDMA) |
| `cell_id` | Export column `cell` (UMTS: RNC + cell id combined; CDMA: BID) |
| `unit` / `unit_type` | Export column `unit` as delivered: PSC for UMTS, PCI for LTE, otherwise unlabelled |
| `operator` | `{name, reference}` only for a verified MCC/MNC mapping in config; otherwise `null` → show MCC/MNC |
| `location_basis` | Always `estimated`: the computed cell location, not a mast |
| `acquisition_method` | `export` (bulk CSV), `area_api` (area search) or `cell_api` (single lookup) |
| `coordinate_precision` | `export_as_delivered`, `coarse_api_estimate` (API, 2 decimals for MCC 404–406) or `api_rounded` |
| `coordinate_decimals` / `coordinate_uncertainty_m` | Decimals the source documents, and half the rounding step in metres (557 m for 2 decimals). About the coordinates only, not the radio range |
| `precision_note` | Warning text for coarse records (`null` otherwise) |
| `source_retrieved_at` | When RailVerse received an API record; API records have no `source_created_at`/`source_updated_at` |
| `estimated_range_m` | Source's estimated range in metres. Not guaranteed coverage. `null` if not reported |
| `sample_count` | Measurements assigned to the cell, not connected devices |
| `quality` | RailVerse label `high`/`medium`/`low`/`unknown` ([data quality](opencellid-data-quality.md)) |
| `source_updated_at` | When the source last saw/updated the cell; not proof it is on air |
| `distance_km` | Nearby search only: distance from the query point to the estimated location |

## Shared filters

`region` (configured code), `acquisition` (comma list: `export,area_api,cell_api`), `radio` (comma list: `GSM,UMTS,LTE,NR,NBIOT,CDMA`, case-insensitive), `quality` (comma
list), `mcc` (200–799), `mnc` (0–32767), `min_samples`, `max_range_m`.

## `GET /cell-locations`

Map viewport, identifier search or route corridor. Ordered by `sample_count` (best-supported first), then id.

| Param | |
|---|---|
| `bbox` | `minLng,minLat,maxLng,maxLat` |
| `area_code`, `cell_id` | exact identifier match |
| `train` + `corridor_km` | cells within `corridor_km` (0.1–10) of the train's route; 404 if the train is unknown |
| `limit` | 1–2000 (default 2000) |

`meta`: `count`, `truncated` (more matched than `limit`), `limit`, `region`, `corridor_km`.

```
GET /api/v1/cell-locations?bbox=77.1,28.5,77.3,28.7&radio=LTE,NR&mcc=404&mnc=99
```

## `GET /cell-locations/nearby`

`latitude`, `longitude` (required), `radius_km` (0.01–25, default 2), `limit` (1–200, default 50) + shared filters.
Closest first, each with `distance_km`. `meta`: `count`, `radius_km`, `centre`.

```
GET /api/v1/cell-locations/nearby?latitude=28.6139&longitude=77.2090&radius_km=5&radio=LTE
```

## `GET /cell-locations/{id}`

One stored cell; 404 if unknown.

## `GET /cell-locations/statistics?region=delhi-ncr`

Totals and distributions for a region: `total_cells`, `by_radio`, `by_quality`, `by_sample_count`,
`by_estimated_range_m`, `operators` (count of MCC/MNC pairs), `freshness` (oldest/newest `source_updated_at`, counts by
age band), `outside_region` (stored rows outside the current boundary), `not_in_latest_full_export`, `last_import` and
`last_full_import` (snapshot date, counters, `valid_row_percent`, `valid_coordinate_percent`, `duplicate_percent`,
`rejection_counts`).

## `GET /cell-locations/operators?region=`

`[{mcc, mnc, operator, count}]` for every MCC/MNC pair stored. `operator` is `null` unless verified.

## `GET /cell-locations/technologies?region=`

`[{radio_type, count}]`, most common first. Only technologies present in the data appear.

## `GET /cell-locations/regions`

Configured regions (`code`, `name`, `bbox`, `has_polygon`, `places`, `boundary_note`); `meta.default_region`.

## `GET /cell-locations/coverage?region=`

A grid of `grid_degrees` (0.05°, about 5.5 km) squares over the region box: `rows`, `cols`, `squares_total`,
`squares_with_cells`, `squares_without_cells`, `coverage_percent` and the non-empty `squares`
(`row`, `col`, `min_lat`, `min_lng`, `count`). An empty square is a gap in the dataset, not proof of no service.

## Admin (auth + `is_admin`)

| | |
|---|---|
| `GET /api/v1/admin/cell-imports` | Last 50 imports: mode (`full`/`diff`/`api`), `acquisition_method`, API requests/credits/failures, filters, status, snapshot date, file name, stored raw path, SHA-256, size, all counters, error summary; `meta.last_successful_import_id` |
| `GET /api/v1/admin/cell-imports/api-usage?region=` | API requests and ESTIMATED credits per endpoint (24 h, today UTC), dashboard-confirmed figures, estimated remaining budget, limit confirmation, failures, provider pause, last successful fetch, tile progress, API cell totals ([API area collection](opencellid-api-acquisition.md)) |
| `GET /api/v1/admin/cell-imports/api-usage/reconciliations` | Dashboard usage entries with the local comparison |
| `POST /api/v1/admin/cell-imports/api-usage/reconciliations` | Record dashboard totals: `{"usage_date": "2026-11-06", "endpoints": [{"endpoint": "getInArea", "requests": 12, "credits": 288}], "daily_limit": 5000, "note": "..."}` (no API request is made) |
| `GET /api/v1/admin/cell-imports/{id}/errors` | Stored rejected rows (100 per page): line number, code, message, raw row |

401 without a token, 403 for non-admins. Imports themselves are run from the command line.
