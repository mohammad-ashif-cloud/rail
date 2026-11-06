# Database

MySQL 8.4, `utf8mb4_unicode_ci`. All timestamps in UTC. Timetable `time` columns are IST local times.
Migrations: `backend/database/migrations/2026_10_31_1000*`.

## Reference data

### `stations`
| column | notes |
|---|---|
| `code` | unique, ≤ 12 chars (station code) |
| `name`, `city`, `state`, `railway_zone`, `address` | as provided by the source (city is not in the open dataset) |
| `latitude`, `longitude` | `decimal(9,6)`, nullable (about 270 stations have none) |
| `data_source` | provenance, e.g. `datameet-2016`, `test-fixture` |

Indexes: `code` (unique), `name`, `state`, `railway_zone`.

### `trains`
`train_number` (unique), `name`, `train_type`, `railway_zone`, `source_station_id` / `destination_station_id`
(FK → stations, null on delete), `distance_km`, `duration_minutes`, `departure_time`, `arrival_time`, `classes`
(JSON array such as `["2A","3A","SL"]`), `return_train_number`, `is_active`, `data_source`.
Indexes: `name`, `(train_type, is_active)`, `(source_station_id, destination_station_id)`.

### `train_routes` — ordered timetable points
`train_id` (FK cascade), `station_id` (FK cascade), `sequence`, `day_offset` (1 = departure day), `arrival_time`,
`departure_time`, `halt_minutes`, `distance_km` (null: not in the source).
Unique `(train_id, sequence)`. Indexes `(station_id, departure_time)` for boards and `(station_id, train_id)`.

The open dataset includes **pass-through timing points** (`halt_minutes = 0`): 282,501 of 406,320 rows.
`TrainRoute::scopeHalting()` selects origin, destination and stops with a halt.

### `railway_providers`
`key` (unique), `name`, `is_active` (operator kill-switch), `priority`, `capabilities` (JSON), `last_success_at`,
`last_failure_at`, `failure_count`.

## Tracking

### `train_journeys`
One row per train per journey date (IST departure date). `running_status`, `started_at`, `completed_at`.
Unique `(train_id, journey_date)`; index `(journey_date, running_status)`.

### `train_live_status` — latest observation per journey
`journey_id` (unique FK), `provider_id`, `latitude`, `longitude`, `speed_kmh`, `delay_minutes`, `location_type`
(`reported|estimated|scheduled|unknown`), `last_station_id`, `next_station_id`, `status_text`, `last_reported_at`.
Index `(location_type, last_reported_at)` for the radar query.

### `train_status_history`
Append-only history (written when position, delay or station changes, or every ≥ 5 minutes).
Index `(journey_id, recorded_at)`. Pruned after 30 days.

### `provider_sync_logs`
`provider_id`, `endpoint`, `success`, `response_code`, `duration_ms`, `error_message` (internal, credential-free),
`created_at`. Index `(provider_id, created_at)`. Pruned after 14 days.

## Users

Laravel `users`, `personal_access_tokens` (Sanctum), `notifications` (database channel), and:

- `saved_trains`: `user_id`, `train_id`, `label`; unique `(user_id, train_id)`.
- `alerts`: `user_id`, `train_id`, `station_id` (nullable), `alert_type` (`delay_exceeds|approaching_station`),
  `threshold_minutes`, `is_active`, `last_triggered_at`; indexes `(train_id, is_active)`, `user_id`.

## Seeding and import

- `php artisan db:seed` seeds only the provider registry. No railway records are invented.
- `php artisan railverse:dataset:download` + `railverse:dataset:import` load the CC0 dataset idempotently (upserts).
  Placeholder codes (`XX-…`) are skipped; codes referenced only by schedules are created without coordinates.
  Imported counts on 2026-10-31: 8,966 stations (8,697 with coordinates), 5,140 trains, 406,320 timetable points.

## Cell locations (OpenCelliD)

`cell_locations` (estimated cell positions, unique on source + radio + MCC + MNC + area + cell), `cell_dataset_imports`
(one row per import run: snapshot date, SHA-256, counters, status) and `cell_import_errors` (rejected rows). Separate
from `cell_towers`, which is learned from passengers' phones. `users.is_admin` gates the import status API. Details:
[opencellid-integration.md](opencellid-integration.md), [opencellid-data-import.md](opencellid-data-import.md).
