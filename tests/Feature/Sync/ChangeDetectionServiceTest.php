<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\Sale;
use App\Models\SyncRun;
use App\Services\Sync\AccountSyncService;
use App\Services\Sync\ChangeDetectionService;
use App\Services\Sync\SyncPause;
use App\Services\Sync\SyncRequest;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi();
    foreach (['acct_a', 'acct_b', 'acct_c'] as $id) {
        Account::factory()->create(['external_id' => $id]);
        $this->api->addSale($id, "{$id}-1", '2026-12-10 12:00');
    }
    $this->detect = fn () => app(ChangeDetectionService::class)->detect(now());
    // One full cycle, with every queued sync run inline and succeeding.
    $this->cycle = function (): void {
        foreach (($this->detect)() as $request) {
            app(AccountSyncService::class)->sync($request->accountId, $request->kind, $request->snapshot);
        }
    };
    $this->kinds = fn (array $requests) => collect($requests)
        ->mapWithKeys(fn (SyncRequest $request) => [Account::findOrFail($request->accountId)->external_id => $request->kind])
        ->all();
});

it('backfills accounts that have never been synced', function () {
    expect(($this->kinds)(($this->detect)()))
        ->toBe(['acct_a' => SyncKind::Backfill, 'acct_b' => SyncKind::Backfill, 'acct_c' => SyncKind::Backfill]);
});

it('spends one free request and no paid one when nothing changed', function () {
    ($this->cycle)();
    [$paid, $free] = [$this->api->transactionRequests, $this->api->analyticsRequests];

    expect(($this->detect)())->toBe([])
        ->and($this->api->transactionRequests)->toBe($paid)
        ->and($this->api->analyticsRequests)->toBe($free + 1);
});

it('queues only the account that sold', function () {
    ($this->cycle)();
    $this->api->addSale('acct_b', 'acct_b-2', '2026-12-11 14:50');

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_b' => SyncKind::Incremental]);
});

it('reconciles an account whose refunds changed', function () {
    ($this->cycle)();
    $this->api->setStatus('acct_c', 'acct_c-1', 'undo');

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_c' => SyncKind::Reconcile]);
});

it('does not pay for a payout, which moves a sale from loading to done', function () {
    $this->api->addSale('acct_a', 'acct_a-2', '2026-12-11 14:00', status: 'loading');
    ($this->cycle)();
    $paid = $this->api->transactionRequests;

    $this->api->setStatus('acct_a', 'acct_a-2', 'done');

    expect(($this->detect)())->toBe([])
        ->and($this->api->transactionRequests)->toBe($paid);
});

it('still applies a refund that shows up when the analytics range moves overnight', function () {
    ($this->cycle)();
    $this->api->setStatus('acct_c', 'acct_c-1', 'undo');
    $this->travel(1)->days();

    expect(($this->kinds)(($this->detect)()))
        ->toBe(['acct_a' => SyncKind::Incremental, 'acct_b' => SyncKind::Incremental, 'acct_c' => SyncKind::Reconcile]);

    ($this->cycle)();
    expect(Sale::query()->where('external_id', 'acct_c-1')->value('status'))->toBe('undo');
});

it('reconciles a synced account that has no committed baseline yet', function () {
    ($this->cycle)();
    Account::query()->where('external_id', 'acct_b')->update(['analytics_snapshot' => null]);

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_b' => SyncKind::Reconcile]);
});

it('detects the same change again until a sync commits it', function () {
    ($this->cycle)();
    $this->api->addSale('acct_a', 'acct_a-2', '2026-12-11 14:50');

    ($this->detect)(); // its job fails, so no snapshot is committed

    expect(($this->kinds)(($this->detect)()))->toBe(['acct_a' => SyncKind::Incremental]);
});

it('syncs every account once a day, when the analytics range moves', function () {
    ($this->cycle)();
    $this->travel(1)->days();

    expect(($this->kinds)(($this->detect)()))
        ->toBe(['acct_a' => SyncKind::Incremental, 'acct_b' => SyncKind::Incremental, 'acct_c' => SyncKind::Incremental]);
});

it('falls back to a normal sync for every account when the analytics are unavailable', function () {
    ($this->cycle)();
    $this->api->analyticsFailure = new TransientApiException('fansapi returned HTTP 503');

    $requests = ($this->detect)();

    expect(($this->kinds)($requests))
        ->toBe(['acct_a' => SyncKind::Incremental, 'acct_b' => SyncKind::Incremental, 'acct_c' => SyncKind::Incremental])
        ->and($requests[0]->snapshot)->toBeNull();
});

it('pauses syncing when the team is blocked', function () {
    $this->api->analyticsFailure = TeamBlockedException::outOfCredits();

    expect(($this->detect)())->toBe([])
        ->and(app(SyncPause::class)->isPaused())->toBeTrue();
});

it('does nothing while syncing is paused', function () {
    app(SyncPause::class)->pause();

    expect(($this->detect)())->toBe([])
        ->and($this->api->analyticsRequests)->toBe(0);
});

it('records each detection run with the free requests it made', function () {
    ($this->detect)();

    $run = SyncRun::sole();
    expect($run->kind)->toBe(SyncKind::Detect)
        ->and($run->outcome)->toBe(RunOutcome::Succeeded)
        ->and([$run->requests, $run->credits_used])->toBe([4, 0]); // one team call, three per-account calls
});
