<?php

/*
| Static cell-location data from the OpenCelliD community database (docs/opencellid-integration.md).
|
| This is where mobile network cells are estimated to be, imported from downloaded exports. It says nothing about which
| cell a train or phone is connected to, and is kept apart from the passenger-learned `cell_towers` table.
*/
return [

    // Off: the cell-location API answers 503 and no OpenCelliD API request is ever made. The import command still works.
    'enabled' => (bool) env('OPENCELLID_ENABLED', false),

    // Value stored in `cell_locations.source` and `cell_dataset_imports.source`.
    'source' => env('OPENCELLID_SOURCE', 'opencellid'),

    'default_region' => env('OPENCELLID_DEFAULT_REGION', 'delhi-ncr'),

    /*
    | Optional single-cell / area lookups (https://wiki.opencellid.org/docs/api/overview). The key is sent as the `key`
    | query parameter, so it is never logged: errors are reported without the request URL.
    | Limits (verified 2026-11-06): 1,000 credits per user per day; getInArea returns at most 50 cells per call and refuses
    | boxes over 4,000,000 m². API coordinates are rounded to 2 decimals for MCC 404-406 (India), so API results are only
    | displayed by the lookup command and never written into `cell_locations`.
    */
    'api' => [
        'key' => env('OPENCELLID_API_KEY'),
        'base_url' => env('OPENCELLID_API_BASE_URL', 'https://opencellid.org'),
        'timeout' => (int) env('OPENCELLID_API_TIMEOUT', 10),
        'max_bbox_m2' => 4_000_000,
        'max_area_results' => 50,

        /*
        | Credit accounting (docs/opencellid-api-acquisition.md "Credit accounting"). RailVerse only KNOWS how many HTTP
        | requests it sent; credits are ESTIMATED with the per-endpoint rules below, and CONFIRMED only by figures the
        | owner copies from the OpenCelliD dashboard (railverse:opencellid:reconcile). Remaining credit is always an
        | estimate. The budget (limit − reserve) applies to a rolling 24-hour window, because the provider's reset time
        | is unconfirmed; every request first reserves its worst case and is refused if that does not fit.
        |
        | The 5,000 limit is what the dashboard showed on 2026-11-06 (the public docs say 1,000): confirm it on the
        | dashboard and record it with a reconciliation; the status report warns while it is unconfirmed or stale.
        */
        'daily_credit_limit' => (int) env('OPENCELLID_DAILY_CREDIT_LIMIT', 5000),
        'credit_reserve' => (int) env('OPENCELLID_CREDIT_RESERVE', 500),
        'window_hours' => 24,
        'limit_confirmation_max_age_days' => 7,

        /*
        | Estimates, not tariffs. Fitted to one day of dashboard evidence (2026-11-06: getInArea 12 requests / 288
        | credits, exactly the 288 cells returned, with the two empty answers absent from the dashboard; getInAreaSize
        | 4 requests / 8 credits). Re-check them against every reconciliation and change them here if they drift.
        | Before sending, a request reserves per_request + per_result × the page limit (its worst case).
        */
        'credit_estimates' => [
            '/cell/getInArea' => ['per_request' => 0, 'per_result' => 1, 'basis' => 'dashboard 2026-11-06: credits = cells returned'],
            '/cell/getInAreaSize' => ['per_request' => 2, 'per_result' => 0, 'basis' => 'dashboard 2026-11-06: 2 per request'],
            '/cell/get' => ['per_request' => 1, 'per_result' => 0, 'basis' => 'unverified: no dashboard evidence yet'],
        ],
        // A failed request's cost is unknown: count at least this (or the endpoint's per_request, if higher).
        'failed_request_credits' => 1,
        // Unknown endpoints (should not happen) are estimated at this conservative cost.
        'unknown_endpoint_credits' => 50,
        // After HTTP 429 / code 7 nothing is sent for this long (the provider's reset time is undocumented).
        'rate_limit_cooldown_seconds' => (int) env('OPENCELLID_API_COOLDOWN_SECONDS', 3600),
        // Transient failures (5xx, timeouts, code 1/5 from area endpoints): attempts per request and waits between them.
        'max_attempts' => 3,
        'backoff_seconds' => [2, 10],
        // A tile that failed this often is left failed; this many failing tiles in a row stops the run (outage).
        'max_tile_failures' => 3,
        'max_consecutive_tile_failures' => 5,
    ],

    /*
    | Area collection through cell/getInArea (railverse:opencellid:fetch-area).
    */
    'area_fetch' => [
        // Tiles stay below max_bbox_m2 × this factor, measured on the WGS84 sphere with the equatorial radius
        // (an over-estimate, so a tile accepted here is never too big for the provider).
        'area_safety_factor' => 0.9,
        'default_tile_km' => 1.8,
        // Dense tiles are split into quadrants down to this side length rather than paged deeply.
        'min_tile_km' => 0.25,
        // Above this many cells a tile is split instead of paged (results can reorder between pages).
        'max_paged_count' => 250,
        // Paged to the end but fewer unique cells than counted: accepted within this gap.
        'count_tolerance_percent' => 2,
        'count_tolerance_min' => 2,
        // Beyond the tolerance but below this share, a fully paged tile is kept as partial_with_known_gap (gap recorded)
        // instead of being split and fetched again. At or above it, the tile is split (or partial at the smallest size).
        'known_gap_max_percent' => 10,
    ],

    'import' => [
        // Raw exports are copied here (storage/app/private/...) before import and kept as the source snapshot.
        'raw_path' => 'cell-data/raw',
        'chunk_size' => 1000,
        // Every rejected row is counted; only this many are stored in cell_import_errors per import.
        'max_stored_errors' => 1000,
    ],

    /*
    | Import regions. `bbox` is applied first (cheap); `polygon` ([lng, lat] ring, optional) refines it.
    | The Delhi/NCR box is a pilot extraction area, not an official NCR boundary.
    */
    'regions' => [
        'delhi-ncr' => [
            'name' => 'Delhi/NCR (pilot area)',
            'bbox' => ['min_lat' => 28.00, 'max_lat' => 29.20, 'min_lng' => 76.40, 'max_lng' => 77.80],
            'polygon' => null,
            'places' => ['Delhi', 'New Delhi', 'Gurugram', 'Faridabad', 'Ghaziabad', 'Noida', 'Greater Noida', 'Sonipat'],
        ],
    ],

    /*
    | RailVerse quality labels (not an OpenCelliD score). `samples` = measurements assigned to the cell; `range` = the
    | source's estimated cell range in metres. Neither says anything about whether the cell is on air today.
    */
    'quality' => [
        'high_min_samples' => 10,
        'high_max_range_m' => 3000,
        'medium_min_samples' => 3,
        'low_range_m' => 10000,
    ],

    /*
    | MCC/MNC → operator names. Deliberately empty: only add an entry with a verifiable public source in `reference`
    | (for example the national numbering plan). Until then the UI shows MCC/MNC only.
    | Shape: '404-10' => ['name' => '...', 'reference' => 'https://...'].
    */
    'operators' => [],

    'api_limits' => [
        // Bounded results for the map (viewport) and nearby search.
        'max_index_results' => 2000,
        'max_nearby_results' => 200,
        'max_nearby_radius_km' => 25,
        'max_corridor_km' => 10,
        'cache_seconds' => (int) env('OPENCELLID_CACHE_SECONDS', 600),
        // Coverage grid cell size in degrees (about 5.5 km at Delhi's latitude).
        'coverage_grid_degrees' => 0.05,
    ],

    // Required by CC BY-SA 4.0 and https://wiki.opencellid.org/docs/attribution (checked 2026-11-06).
    'attribution' => [
        'text' => 'Cell tower data from OpenCellID, licensed under CC BY-SA 4.0.',
        'source_url' => 'https://opencellid.org',
        'licence' => 'CC BY-SA 4.0',
        'licence_url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
        'modifications' => 'RailVerse keeps only cells inside its pilot regions, drops records that fail validation and adds its own quality labels.',
    ],
];
