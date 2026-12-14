<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Models\Sale;
use App\Models\SyncRun;
use App\Services\Reports\ReportCache;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC')); // 10:00 New York
    $this->ava = Account::factory()->create(['display_name' => 'Ava']);
    Account::factory()->create(['display_name' => 'Bea']);
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 14:00:00')->gross(2500, 2000)->ofType('tip')->create(); // 09:00, Shift 1
    $this->run = fn (int $minutesAgo, SyncKind $kind = SyncKind::Detect, int $requests = 1, int $credits = 0) => SyncRun::query()->create([
        'kind' => $kind,
        'outcome' => RunOutcome::Succeeded,
        'requests' => $requests,
        'credits_used' => $credits,
        'rows_upserted' => 0,
        'started_at' => now()->subMinutes($minutesAgo),
        'finished_at' => now()->subMinutes($minutesAgo),
    ]);
});

it('returns the report for the current window', function () {
    ($this->run)(5);

    $this->getJson('/api/report')
        ->assertOk()
        ->assertJsonPath('data.window.first_date', '2026-11-12')
        ->assertJsonPath('data.window.timezone', 'America/New_York')
        ->assertJsonPath('data.shifts.0.hours', '5am–1pm')
        ->assertJsonPath('data.currencies.0.currency', 'USD')
        ->assertJsonPath('data.currencies.0.most_profitable', [1])
        ->assertJsonPath('data.currencies.0.shift_totals.1.gross', 2500)
        ->assertJsonPath('data.currencies.0.shift_totals.1.categories.tips.net', 2000)
        ->assertJsonPath('data.currencies.0.models.0.name', 'Ava')
        ->assertJsonPath('data.currencies.0.models.0.shifts.1.sales', 1)
        ->assertJsonPath('data.currencies.0.models.1.name', 'Bea')
        ->assertJsonPath('data.currencies.0.models.1.total.gross', 0)
        ->assertJsonPath('data.sync.is_stale', false)
        ->assertJsonPath('data.sync.last_synced_at', '2026-12-11T14:55:00+00:00');
});

it('marks the data stale when the last successful sync is over 30 minutes old', function () {
    ($this->run)(31);

    $this->getJson('/api/report')->assertJsonPath('data.sync.is_stale', true);
});

it('marks the data stale while syncing is paused', function () {
    ($this->run)(5);
    app(SyncPause::class)->pause();

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.is_stale', true)
        ->assertJsonPath('data.sync.paused_until', '2026-12-11T16:00:00+00:00');
});

it('stops "last synced" at the last check before a change that is still waiting, so dead workers show', function () {
    ($this->run)(50);              // all applied
    ($this->run)(35);              // found a change; its job never ran
    ($this->run)(5);               // later checks keep running in the scheduler
    $this->ava->update(['sync_requested_at' => now()->subMinutes(35)->subSecond()]);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.last_synced_at', '2026-12-11T14:10:00+00:00')
        ->assertJsonPath('data.sync.is_stale', true)
        ->assertJsonPath('data.sync.waiting_accounts', 1)
        ->assertJsonPath('data.sync.waiting_since', '2026-12-11T14:24:59+00:00');
});

it('counts an account that failed before and is queued again, so dead workers still show', function () {
    ($this->run)(50);
    ($this->run)(5);
    $this->ava->update(['last_error' => 'fansapi returned HTTP 502', 'sync_requested_at' => now()->subMinutes(40)]);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.last_synced_at', '2026-12-11T14:10:00+00:00')
        ->assertJsonPath('data.sync.is_stale', true)
        ->assertJsonPath('data.sync.waiting_accounts', 1)
        ->assertJsonPath('data.sync.failing_accounts', 1);
});

it('keeps the data fresh while a queued sync has waited less than 30 minutes', function () {
    ($this->run)(20);
    ($this->run)(5);
    $this->ava->update(['sync_requested_at' => now()->subMinutes(5)->subSecond()]);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.last_synced_at', '2026-12-11T14:40:00+00:00')
        ->assertJsonPath('data.sync.is_stale', false)
        ->assertJsonPath('data.sync.waiting_accounts', 1);
});

it('has no "last synced" time while the very first sync is still waiting', function () {
    ($this->run)(5);
    $this->ava->update(['sync_requested_at' => now()->subMinutes(5)->subSecond()]);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.last_synced_at', null)
        ->assertJsonPath('data.sync.is_stale', true);
});

it('says syncing is off, not stale, when no fansapi key is set', function () {
    config(['fansapi.key' => '']);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.sync_enabled', false)
        ->assertJsonPath('data.sync.is_stale', false)
        ->assertJsonPath('data.sync.last_synced_at', null);
});

it('reports API use over the last 24 hours', function () {
    ($this->run)(5);
    ($this->run)(60, SyncKind::Incremental, requests: 3, credits: 3);
    ($this->run)(60 * 48, SyncKind::Backfill, requests: 250, credits: 250);

    $this->getJson('/api/report')
        ->assertJsonPath('data.sync.requests_24h', 4)
        ->assertJsonPath('data.sync.credits_24h', 3);
});

it('serves repeated requests from the cache until a sync clears it', function () {
    ($this->run)(5);
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 2500);

    Sale::factory()->for($this->ava)->soldAt('2026-12-11 14:30:00')->gross(1000)->create();
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 2500);

    app(ReportCache::class)->forget();
    $this->getJson('/api/report')->assertJsonPath('data.currencies.0.total.gross', 3500);
});
