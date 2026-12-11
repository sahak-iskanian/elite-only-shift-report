<?php

declare(strict_types=1);

it('reads the fansapi settings from the environment with safe defaults', function () {
    expect(config('fansapi.base_url'))->toBe('https://fansapi.test/api')
        ->and(config('fansapi.page_size'))->toBe(100)
        ->and(config('fansapi.timezone'))->toBe('America/New_York')
        ->and(config('fansapi.report_days'))->toBe(30)
        ->and(config('fansapi.accounts'))->toBe([])
        ->and(config('fansapi.retry_backoff_seconds'))->toBe([10, 60, 300]);
});
