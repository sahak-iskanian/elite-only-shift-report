<?php

declare(strict_types=1);

use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

it('pauses all syncing for the configured time and resumes on request', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $pause = app(SyncPause::class);

    expect($pause->isPaused())->toBeFalse();

    $pause->pause();
    expect($pause->isPaused())->toBeTrue()
        ->and($pause->pausedUntil()?->toIso8601String())->toBe('2026-12-11T16:00:00+00:00');

    $this->travel(61)->minutes();
    expect($pause->isPaused())->toBeFalse();

    $pause->pause();
    $pause->resume();
    expect($pause->isPaused())->toBeFalse();
});
