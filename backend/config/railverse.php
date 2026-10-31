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
        'cache_seconds' => (int) env('RAILVERSE_PROVIDER_CACHE_SECONDS', 60),

        'railradar' => [
            'enabled' => (bool) env('RAILRADAR_ENABLED', false),
            'base_url' => env('RAILRADAR_BASE_URL', 'https://api.railradar.in/v1'),
            'api_key' => env('RAILRADAR_API_KEY'),
            'timeout' => (int) env('RAILRADAR_TIMEOUT', 8),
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
    ],
];
