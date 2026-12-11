<?php

declare(strict_types=1);

return [
    // Connection. The key is read from .env only and never logged.
    'base_url' => env('FANSAPI_BASE_URL', 'https://app.fansapi.com/api'),
    'key' => env('FANSAPI_KEY'),
    'timeout_seconds' => (int) env('FANSAPI_TIMEOUT', 30),

    // 100 is the API's maximum page size (live test: 101 returns 422).
    'page_size' => 100,

    // Optional comma-separated allow-list of account ids. Empty means every connected account.
    'accounts' => array_values(array_filter(array_map('trim', explode(',', (string) env('FANSAPI_ACCOUNTS', ''))))),

    // Report rules.
    'timezone' => 'America/New_York',
    'report_days' => 30,
    'stale_after_minutes' => 30,

    // Sync rules.
    'overlap_minutes' => (int) env('SYNC_OVERLAP_MINUTES', 120),
    'analytics_span_days' => 60,
    'summary_concurrency' => 20,
    'pause_minutes' => (int) env('SYNC_PAUSE_MINUTES', 60),
    'retry_backoff_seconds' => [10, 60, 300],
];
