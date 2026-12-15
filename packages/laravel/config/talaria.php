<?php

declare(strict_types=1);

return [
    // Empty means the SDK derives https://ingest-<cell>.newtalaria.com from the key.
    'url' => env('TALARIA_URL'),
    'api_key' => env('TALARIA_API_KEY'),
    'release' => env('TALARIA_RELEASE'),
    'commit_sha' => env('TALARIA_COMMIT_SHA'),
    'service' => env('TALARIA_SERVICE_NAME', env('APP_NAME', 'laravel')),
    'min_level' => env('TALARIA_MIN_LEVEL', 'warning'),
    // Extra key names for the default scrubber, comma separated.
    'scrub_fields' => array_values(array_filter(array_map('trim', explode(',', (string) env('TALARIA_SCRUB_FIELDS', ''))))),
    'identify_users' => filter_var(env('TALARIA_IDENTIFY_USERS', true), FILTER_VALIDATE_BOOLEAN),

    // Inject @newtalaria/browser into HTML responses. Replay and heatmaps
    // still wait for the project config. Set TALARIA_BROWSER=false to skip.
    'browser' => filter_var(env('TALARIA_BROWSER', true), FILTER_VALIDATE_BOOLEAN),
    'browser_sdk_version' => env('TALARIA_BROWSER_SDK_VERSION', '0.6.0'),
    'browser_api_key' => env('TALARIA_BROWSER_API_KEY'),
];
