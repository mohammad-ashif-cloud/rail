# Cell-location data quality

All figures come from stored records and import logs; nothing is estimated or filled in. Read them with the source's
own caveats: `samples` counts measurements, not devices; `range` is an estimate, not coverage; `updated` is when the
source last saw a cell, not proof it is on air today; a missing cell does not mean there is no service.

## Quality labels (RailVerse, not OpenCelliD)

Assigned at import from `samples` and `range`, thresholds in `config/opencellid.php` → `quality`:

| Label | Rule (defaults) | Meaning |
|---|---|---|
| `high` | samples ≥ 10 **and** range ≤ 3,000 m | Many supporting measurements, modest estimated range |
| `medium` | otherwise, with samples ≥ 3 and range ≤ 10,000 m | Valid location, limited support |
| `low` | samples < 3 **or** range > 10,000 m | Few measurements or a very large estimated range |
| `unknown` | samples or range missing | Not enough information |

Coordinates are always valid for stored rows (invalid ones are rejected at import), so validity is not part of the
label. **Low-quality records are kept**, labelled, and drawn fainter on the map. They are never silently dropped.
After changing thresholds run `railverse:opencellid:status --reclassify`.

## Report

`railverse:opencellid:status` and `GET /api/v1/cell-locations/statistics` show:

| Check | Where |
|---|---|
| Valid row % / valid coordinate % of the last import | `last_import.valid_row_percent`, `valid_coordinate_percent` |
| Duplicate % (repeated identities in the file, of in-region rows) | `last_import.duplicate_percent` |
| Rejections by reason | `last_import.rejection_counts`, `cell_import_errors` |
| Records skipped as outside the region | `last_import.out_of_region_rows` |
| Stored records outside the region's current boundary | `outside_region` (non-zero after narrowing a region) |
| Distribution by technology / operator / quality | `by_radio`, `operators` endpoint, `by_quality` |
| Distribution by sample count / estimated range | `by_sample_count`, `by_estimated_range_m` |
| Freshness | `freshness`: oldest/newest `source_updated_at`, counts within 6, 6–12, 12–18, > 18 months |
| Geographic coverage gaps | `coverage` endpoint: 0.05° grid, empty squares listed implicitly |
| Cells absent from the latest full export (kept) | `not_in_latest_full_export` |

## API records

Area-search and single-lookup records are coarse (`coordinate_precision = coarse_api_estimate`, ±~560 m from the
rounded point) and carry no source timestamps. Their `samples` is documented as the upstream count "when available,
otherwise 1": in the first live run all 224 records had `samples = 1`, so all are labelled `low`. That label says the
support is unknown or thin; it is not hidden or upgraded. `by_acquisition` and `by_coordinate_precision` in the
statistics show how much of a region rests on coarse API data.

## Operators

No MCC/MNC → operator mapping is configured, so the UI shows `MCC 404 · MNC 10`-style labels. MNC assignments in India
have changed through mergers and re-licensing, and OpenCelliD does not provide names. To add a name, put an entry with a
public, verifiable `reference` (e.g. the DoT/TRAI numbering list) in `config/opencellid.php` → `operators`; entries
without a reference are ignored.

## Measured on synthetic data (MySQL 8.4, 2026-11-06)

A 60,001-row synthetic file (fake MNC 99, generated in a throwaway database that was dropped afterwards) imported in
22 s with 68 MB peak memory; a forced re-import changed nothing (15,000 unchanged); viewport query ~30 ms, nearby 2 km
~35 ms, statistics ~650 ms (cached afterwards), coverage ~100 ms. Real figures for the Delhi export will be known after
the first real import.
