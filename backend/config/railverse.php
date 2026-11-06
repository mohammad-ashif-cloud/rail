<?php

return [

    /*
    | Railway local time. All timetable times are Asia/Kolkata; everything stored is UTC.
    */
    'timezone' => 'Asia/Kolkata',

    /*
    | Allowed browser origins (comma-separated) for CORS.
    */
    'frontend_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_ORIGINS', 'http://localhost:3000'))
    ))),

    /*
    | Freshness thresholds for provider-observed data (seconds since last report).
    */
    'freshness' => [
        'fresh_seconds' => (int) env('RAILVERSE_FRESH_SECONDS', 300),
        'stale_seconds' => (int) env('RAILVERSE_STALE_SECONDS', 1800),
    ],

    /*
    | Radar only shows provider-backed positions reported within this window.
    */
    'radar_window_minutes' => (int) env('RAILVERSE_RADAR_WINDOW_MINUTES', 180),

    /*
    | Nearby trains on a train's route (NearbyTrainsService). A candidate must share a run of consecutive
    | stations with the selected route; one common station is never enough.
    */
    'nearby' => [
        // Minimum consecutive shared stations in one run (2 = one shared segment).
        'min_shared_stations' => (int) env('RAILVERSE_NEARBY_MIN_SHARED_STATIONS', 3),
        'min_shared_km' => (float) env('RAILVERSE_NEARBY_MIN_SHARED_KM', 25),
        // Share of the selected route's length that must be shared.
        'min_overlap_percent' => (float) env('RAILVERSE_NEARBY_MIN_OVERLAP_PERCENT', 5),
        // Consecutive shared stations further apart than this (along the selected route) end a run.
        'max_gap_km' => (float) env('RAILVERSE_NEARBY_MAX_GAP_KM', 60),
        // Best-overlapping candidates whose positions are looked up.
        'max_candidates' => (int) env('RAILVERSE_NEARBY_MAX_CANDIDATES', 80),
        'max_results' => (int) env('RAILVERSE_NEARBY_MAX_RESULTS', 50),
        'overlap_cache_seconds' => (int) env('RAILVERSE_NEARBY_OVERLAP_CACHE_SECONDS', 86400),
        'response_cache_seconds' => (int) env('RAILVERSE_NEARBY_RESPONSE_CACHE_SECONDS', 60),
    ],

    /*
    | Open reference dataset (CC0). Imported locally, never committed.
    */
    'dataset' => [
        'key' => 'datameet-2016',
        'name' => 'datameet/railways open dataset',
        'license' => 'CC0 1.0',
        'url' => 'https://github.com/datameet/railways',
        'collected' => 'circa 2016',
        'raw_base_url' => 'https://raw.githubusercontent.com/datameet/railways/master',
        'files' => ['stations.json', 'trains.json', 'schedules.json'],
        'storage_path' => 'datasets/datameet',
    ],

    'providers' => [
        // Circuit breaker: skip a provider after N consecutive failures for this many seconds.
        'failure_threshold' => 5,
        'cooldown_seconds' => 600,
        // Live status per train is reused this long. Longer saves provider quota; RailRadar itself updates every few minutes.
        'cache_seconds' => (int) env('RAILVERSE_PROVIDER_CACHE_SECONDS', 240),

        'railradar' => [
            'enabled' => (bool) env('RAILRADAR_ENABLED', false),
            'base_url' => env('RAILRADAR_BASE_URL', 'https://api.railradar.in/v1'),
            'api_key' => env('RAILRADAR_API_KEY'),
            'timeout' => (int) env('RAILRADAR_TIMEOUT', 8),
            // Calls per railway day (IST). Developer plan: 30,000/month ≈ 967/day; keep a margin.
            // When spent, pages fall back to stored observations and the timetable.
            'daily_budget' => (int) env('RAILRADAR_DAILY_BUDGET', 900),
            // Share of the daily budget tracking:sync may use; the rest is kept for visitors opening a train.
            'sync_share' => (float) env('RAILRADAR_SYNC_SHARE', 0.5),
        ],

        // Development-only provider. Never active when APP_ENV=production.
        'demo' => [
            'enabled' => (bool) env('RAILVERSE_DEMO_PROVIDER', false),
            'sample_size' => (int) env('RAILVERSE_DEMO_SAMPLE_SIZE', 400),
        ],
    ],

    'alerts' => [
        // Minimum gap between two notifications for the same alert.
        'cooldown_minutes' => 180,
        // A cancellation is notified once per day at most (a journey can be re-recorded while it stays cancelled).
        'cancellation_cooldown_minutes' => 1440,
        // In-app notifications (the user's alert history) are deleted after this many days (privacy policy).
        'notification_retention_days' => 90,
    ],

    /*
    | Passenger-shared positions (opt-in, anonymous): see docs/crowd-positions.md.
    | Raw GPS points are deleted after `retention_minutes`; only the aggregated train position is ever shown.
    */
    'crowd' => [
        'retention_minutes' => 60,
        // Phones that reported within this window make up the train's current position.
        'window_minutes' => 5,
        'max_accuracy_m' => 200,
        // Distance from the train's route (straight lines between stations, so curves need slack).
        'off_route_km' => 12,
        'max_speed_kmh' => 200,
        'max_fix_age_seconds' => 120,
        // One point per phone per this many seconds; more frequent ones are ignored.
        'min_interval_seconds' => 15,
        // A train is rarely early: a position whose scheduled time is further ahead than this is another train.
        'max_ahead_minutes' => 60,
        // Mobile network cells learned from accepted points, offered to the app for estimates without GPS.
        'cells' => [
            // Seen from at least this many accepted points before it is trusted at all.
            'min_samples' => 3,
            // Seen over a wider area than this (bounding-box diagonal): too vague to place a train.
            'max_spread_km' => 20,
            'max_per_route' => 5000,
        ],
    ],

    // Web push delivery of alert notifications (VAPID, RFC 8292). Off while either key is empty.
    'push' => [
        'vapid_public_key' => env('WEB_PUSH_VAPID_PUBLIC_KEY'),
        'vapid_private_key' => env('WEB_PUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEB_PUSH_SUBJECT', 'mailto:admin@example.com'),
        // How long a push service keeps an undelivered message (an alert is stale after an hour).
        'ttl_seconds' => 3600,
        'max_subscriptions_per_user' => 10,
    ],

    /*
    | Requests per minute. Visitors are keyed by their verified IP (see App\Http\VisitorKey);
    | signed-in user features by user id. `frontend_cache_fill` is the shared ceiling for
    | Next.js server fetches that populate its cross-visitor cache and carry no visitor IP;
    | per-visitor page limits at the nginx edge bound how fast those can happen.
    | Policy and reasoning: docs/api.md "Rate limits".
    */
    'rate_limits' => [
        'public' => (int) env('RAILVERSE_RATE_PUBLIC', 240),
        'search' => (int) env('RAILVERSE_RATE_SEARCH', 90),
        'live' => (int) env('RAILVERSE_RATE_LIVE', 30),
        // Cell-location API (viewport refetches while panning the map).
        'cells' => (int) env('RAILVERSE_RATE_CELLS', 120),
        'tools' => (int) env('RAILVERSE_RATE_TOOLS', 20),
        'pnr' => (int) env('RAILVERSE_RATE_PNR', 6),
        'user' => (int) env('RAILVERSE_RATE_USER', 120),
        // Passenger position sharing: one phone sends about 2 per minute; the margin covers a family on one IP.
        'crowd' => (int) env('RAILVERSE_RATE_CROWD', 20),
        'auth_per_ip' => (int) env('RAILVERSE_RATE_AUTH_IP', 10),
        'auth_per_account' => (int) env('RAILVERSE_RATE_AUTH_ACCOUNT', 5),
        'frontend_cache_fill' => (int) env('RAILVERSE_RATE_FRONTEND_CACHE_FILL', 3000),
    ],
];
