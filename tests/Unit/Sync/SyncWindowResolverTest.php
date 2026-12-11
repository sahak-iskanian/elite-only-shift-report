<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\Models\Account;
use App\Services\Sync\SyncWindowResolver;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // The window for this "now" starts at 2026-11-12 05:00 New York = 10:00 UTC.
    $this->now = CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC');
    $this->startFor = fn (array $attributes, SyncKind $kind) => app(SyncWindowResolver::class)
        ->startFor(Account::factory()->make($attributes), $kind, $this->now)
        ->toIso8601String();
});

it('starts a backfill and a reconcile at the window start', function (SyncKind $kind) {
    expect(($this->startFor)(['watermark' => '2026-12-11 14:00:00+00'], $kind))->toBe('2026-11-12T10:00:00+00:00');
})->with([SyncKind::Backfill, SyncKind::Reconcile]);

it('starts an incremental run at the watermark minus the overlap', function () {
    expect(($this->startFor)(['watermark' => '2026-12-11 14:00:00+00'], SyncKind::Incremental))->toBe('2026-12-11T12:00:00+00:00');
});

it('never starts before the window, however old the watermark', function () {
    expect(($this->startFor)(['watermark' => '2026-10-01 00:00:00+00'], SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});

it('starts at the window when there is no watermark yet', function () {
    expect(($this->startFor)([], SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});

it('keeps the earlier start of a walk that is being resumed', function () {
    $resumed = ['watermark' => '2026-12-11 14:00:00+00', 'walk_from' => '2026-11-12 10:00:00+00', 'walk_marker' => 1796000000];

    expect(($this->startFor)($resumed, SyncKind::Incremental))->toBe('2026-11-12T10:00:00+00:00');
});
