<?php

declare(strict_types=1);

use App\Services\Reports\ReportCache;

it('serves the cached report until it is cleared', function () {
    $cache = app(ReportCache::class);

    expect($cache->remember(fn () => 'first'))->toBe('first')
        ->and($cache->remember(fn () => 'second'))->toBe('first');

    $cache->forget();

    expect($cache->remember(fn () => 'third'))->toBe('third');
});
