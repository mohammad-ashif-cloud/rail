# OpenCelliD licensing and attribution

**Status: not legally reviewed.** This page records what the official documentation says and what RailVerse does. It is
not legal advice and not a licence approval. Get written confirmation (from counsel and, where needed, from Unwired
Labs) before public distribution.

## What the documentation says (checked 2026-11-06)

Source: https://wiki.opencellid.org/docs/attribution

- *"OpenCellID data is licensed under CC BY-SA 4.0, including API results, dataset downloads and daily changes."*
- Attribution text: *"Cell tower data from OpenCellID, licensed under CC BY-SA 4.0."*, linking the source
  (https://opencellid.org) and the licence (https://creativecommons.org/licenses/by-sa/4.0/). In plain text, include both URLs.
- Websites/maps: the credit must be visible on the page that shows the data. Apps: keep both links working.
- APIs: include the credit, source link and licence link in response metadata or headers, and show the credit in the
  endpoint documentation.
- If the data is modified, describe the modification next to the credit; keep notices the source supplies.
- Exceptions to attribution must be granted **in writing by Unwired Labs** and apply only to the agreed terms. The page
  gives no separate commercial terms; the access page mentions commercial plans exist. **A paid plan is not documented
  to remove CC BY-SA obligations**, so assume it does not.
- Adapted material must follow the licence's ShareAlike requirements.

Re-checked 2026-11-06 for the API collection: the licence explicitly covers "API results, dataset downloads and daily
changes"; the required wording is unchanged. Using the API (free or paid) does not change the CC BY-SA obligations
unless Unwired Labs grants an exception in writing.

## What RailVerse does

| Where the data appears | Credit |
|---|---|
| `/cell-towers` page | Credit with both links + modification note, under the map and in "What this data is" |
| Live Radar cell layer | MapLibre attribution control (shown whenever the layer is drawn), the legend, and the cell detail card |
| API responses | `meta.attribution` on every cell response + `Link` header (`rel="via"`, `rel="license"`) |
| API documentation | [opencellid-api.md](opencellid-api.md) header |
| Dataset metadata | `cell_dataset_imports`: source, snapshot date, original file name, SHA-256, raw copy path |
| Lookup command | Prints the credit with the result |

Modification note shown with the credit (`config/opencellid.php` → `attribution.modifications`): *"RailVerse keeps only
cells inside its pilot regions, drops records that fail validation and adds its own quality labels."*

This credit is the one deliberate exception to the owner's "no provider names in the UI" rule: it is a licence
requirement.

## Changes RailVerse makes to the data (derived dataset)

1. Geographic subset: only rows inside configured regions (`delhi-ncr` pilot box).
2. API records (when the export is unavailable): coordinates as rounded by the API, retrieval time added, no source
   timestamps; replaced by export records when those are imported.
3. Rejected rows (failed validation, [import](opencellid-data-import.md#rejection-reasons)) are not stored.
4. Duplicate identities in one file: newest `updated` kept. Older data never overwrites newer.
5. `averageSignal = 0` (documented as deprecated, always 0) stored as `null`.
6. Added fields: `quality` (RailVerse label), `acquisition_method`, `coordinate_precision`, `source_retrieved_at`, `region_code`, import metadata.
7. Coordinates stored with 6 decimals (≈ 0.1 m); any finer source precision is rounded.

## ShareAlike obligations (to confirm with counsel)

- If RailVerse **redistributes** the cell data or a derived database (API responses, downloads, bulk exports), that
  derived data must be offered under CC BY-SA 4.0 (or a compatible licence) with the credit and the change notes above.
- Showing the data on a map with the credit is the documented minimum for display. Whether the rest of the site or
  combined datasets (e.g. passenger-learned `cell_towers`) become "adapted material" is a legal question; RailVerse
  keeps the two datasets in separate tables and never merges them, which keeps that line clear.
- Do not add terms or technical measures that restrict others from re-using the CC BY-SA data RailVerse publishes.

## Open items (blockers for public launch of this feature)

- [ ] Counsel review of CC BY-SA 4.0 for public display + public API (ShareAlike scope).
- [ ] Decide whether a commercial plan / written exception from Unwired Labs is needed (contact via the attribution page).
- [ ] Ask OpenCelliD whether collecting a region through `getInArea` over several days is acceptable use (the docs
      recommend downloads for bulk analysis but do not forbid it) and how credits are counted per endpoint.
- [ ] Confirm OpenCelliD's terms of service for the account/token (separate from the data licence) allow server-side use.
- [ ] Survey of India boundary check also applies to anything drawn on the map (existing launch blocker).
