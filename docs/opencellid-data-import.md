# OpenCelliD data import

Imports are manual: download the file, then run one command. Nothing downloads or imports on a schedule, because the
download URL pattern and diff semantics are not documented (see [integration](opencellid-integration.md)).

## 1. Download the India export

1. Sign in at https://opencellid.org, open https://opencellid.org/downloads.php, enter your API token, choose
   **Show files**, and download the India country export (and later the daily diff files).
2. Note the date. Each file can be downloaded twice per day; exports are rebuilt daily by 02:00 GMT and only contain
   cells seen in the last 18 months.
3. Put the file anywhere readable by the backend, e.g. `backend\storage\app\private\cell-data\incoming\` (git-ignored).
   `.gz` files do not need unpacking.

## 2. Dry run first

```powershell
.\rv.cmd artisan railverse:opencellid:import --file=storage/app/private/cell-data/incoming/india.csv.gz --region=delhi-ncr --snapshot-date=2026-11-06 --dry-run
```

A dry run streams and validates the whole file and reports what would be inserted, updated, left unchanged, rejected
(by reason) and skipped as outside the region. It writes nothing: no cells, no import record, no raw copy.

If it says *"The first line looks like data, not a header"*, the file has no header row. Check that its columns follow
the [documented order](https://wiki.opencellid.org/docs/downloads/database-format), then add `--headerless`.

## 3. Import

```powershell
.\rv.cmd artisan railverse:opencellid:import --file=storage/app/private/cell-data/incoming/india.csv.gz --region=delhi-ncr --snapshot-date=2026-11-06
```

Natively (faster for very large files): `cd backend; D:\php84\bin\php.exe artisan railverse:opencellid:import ...`
(uses `backend/.env`, which points at the Docker MySQL on 127.0.0.1).

| Option | Meaning |
|---|---|
| `--file` | Export path (`.csv` or `.csv.gz`); relative paths are resolved from `backend/` |
| `--region` | Region code from `config/opencellid.php` (default `OPENCELLID_DEFAULT_REGION`) |
| `--mode` | `full` (country or full export, default) or `diff` (daily change file) |
| `--snapshot-date` | Export date; default: a `YYYY-MM-DD`/`YYYYMMDD` date in the file name, else the file's modified date (the report says which) |
| `--dry-run` | Validate and report only |
| `--force` | Re-import a file already imported, or apply a diff out of sequence |
| `--chunk-size` | Rows per transaction (default 1000) |
| `--headerless` | File has no header: use the documented column order |

What the command does:

1. SHA-256 of the file. If a **completed** import of the same file, region and source exists, it stops ("already
   imported") unless `--force`.
2. Copies the raw file to `storage/app/private/cell-data/raw/<region>/<YYYYMMDD>-<sha12>-<name>`, kept as the
   source snapshot (git-ignored; never committed).
3. Creates a `cell_dataset_imports` row (`running`), streams the file row by row (memory stays flat; a 60,000-row file
   peaked at 68 MB in the container), validates, filters to the region, and writes chunks in one transaction each.
4. Saves counters after every chunk, then marks the import `completed` (or `failed` with `error_summary`) and invalidates
   all cached API responses.

Only one import runs at a time (cache lock `opencellid:import`).

### Write rules (idempotent, never destructive)

- Identity: `source + radio_type + mcc + mnc + area_code + cell_id` (unique index).
- New identity → insert. Existing identity → updated only if the incoming `updated` timestamp is **the same or newer**
  and something changed; otherwise counted as *unchanged* (still marked as present in this snapshot).
- Duplicate identities within one file: the copy with the newest `updated` wins; the rest are counted as duplicates.
- **Nothing is deleted.** A full export only adds and refreshes. Cells missing from the latest full export stay, and
  `railverse:opencellid:status` reports how many (`not_in_latest_full_export`).

### Failure and recovery

If an import fails part-way (database outage, bad file), the chunks already written are complete and valid and stay
in place; the import is marked `failed` with the reason. Fix the cause and **run the same command again**: the failed
import does not count as "already imported", and re-applying rows is harmless (the write rules above). There is no
staging/swap step because nothing is ever removed.

## 4. Daily diffs

```powershell
.\rv.cmd artisan railverse:opencellid:import --file=storage/app/private/cell-data/incoming/cell_towers_diff-2026-11-07.csv.gz --mode=diff --region=delhi-ncr --snapshot-date=2026-11-07
```

- A diff needs a completed import of the region first (full export).
- Its date must be **exactly one day after** the newest completed snapshot. A gap stops the import:
  *"Daily diffs from X to Y are missing. Import them in order, or import a fresh full export (full refresh required)."*
  A diff that is not newer is refused as a replay. `--force` overrides both (use it knowingly).
- Diffs are applied as upserts with the newest-wins rule. Deletions are not documented and so never inferred.
- The documentation does not say whether diff files cover the whole world or contain full rows; the importer only
  relies on the documented column layout. Ask OpenCelliD support before automating diffs.
- **Not scheduled.** Add a schedule only once the official download process for diffs has been verified (and the
  owner approves the token being used by a server job).

## 5. Check the result

```powershell
.\rv.cmd artisan railverse:opencellid:status --region=delhi-ncr
```

Shows the last 10 imports (snapshot date, file, checksum, counters, status) and the data-quality report
([data quality](opencellid-data-quality.md)). Admins can also read `GET /api/v1/admin/cell-imports`.
After changing quality thresholds: `railverse:opencellid:status --reclassify`.

## Rejection reasons

| Code | Meaning |
|---|---|
| `column_count` | Row has fewer columns than the header |
| `invalid_radio` | Not GSM, UMTS (or WCDMA), LTE, NR, NBIOT or CDMA |
| `invalid_mcc` | Not an integer 200–799 |
| `invalid_mnc` | Missing, negative, > 999 (> 32767 for CDMA SID) |
| `invalid_area` | Missing or above 65,535 (16,777,215 for NR TAC) |
| `invalid_cell` | Missing or above the technology's limit (GSM/CDMA 16 bit, UMTS/LTE/NB-IoT 28 bit, NR 36 bit) |
| `invalid_unit` | Present but not an integer 0–65,535 |
| `invalid_coordinates` | Missing, non-numeric, out of range, or exactly 0,0 |
| `invalid_number` | `range`, `samples`, `changeable` or `averageSignal` not a valid integer |
| `invalid_timestamp` | `created`/`updated` before 2000 or more than a day in the future |

Every rejection is counted (`rejection_counts`); the first 1,000 rows per import are stored in `cell_import_errors`
with the source line number and raw row.

## Optional API lookup

```powershell
.\rv.cmd artisan railverse:opencellid:lookup --mcc=404 --mnc=10 --area=1234 --cell=5678 --radio=LTE
```

Uses an estimated 1 credit (unverified; recorded in the request ledger, see [credit accounting](opencellid-api-acquisition.md#credit-accounting)) and prints the answer. With `--store` it saves the cell as a
`cell_api` record (coarse coordinates, never over an export record); see [API area collection](opencellid-api-acquisition.md). Requires `OPENCELLID_ENABLED=true` and `OPENCELLID_API_KEY`; otherwise no request is made.
