<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\Sale;
use App\Models\SyncRun;
use App\Services\Reports\ReportCache;
use App\Services\Sync\AccountSyncService;
use Carbon\CarbonImmutable;
use Tests\Support\FakeFansApi;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC')); // 10:00 New York
    $this->api = fakeFansApi(); // page size 2
    $this->account = Account::factory()->create(['external_id' => 'acct_a']);
    $this->sync = fn (SyncKind $kind = SyncKind::Incremental, ?AnalyticsSummary $snapshot = null) => app(AccountSyncService::class)->sync($this->account->id, $kind, $snapshot);
    $this->snapshot = new AnalyticsSummary(new DateRange('2026-11-12', '2027-01-10'), 6, 0, 0, 21000, 16800);
});

/** Six sales, three pages of two, the newest at 14:00 UTC. Gross 1000..6000 cents, 21000 in all. */
function sixSalesOnThreePages(FakeFansApi $api): void
{
    $times = ['2026-12-11 14:00', '2026-12-11 10:00', '2026-12-11 05:00', '2026-12-10 19:00', '2026-12-10 09:00', '2026-12-09 21:00'];
    foreach ($times as $i => $soldAt) {
        $api->addSale('acct_a', "tx{$i}", $soldAt, grossCents: 1000 * ($i + 1));
    }
}

it('resumes an interrupted backfill at the failed page and ends with the same totals', function () {
    sixSalesOnThreePages($this->api);
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502'), afterPages: 1);

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class);

    $account = $this->account->fresh();
    expect(Sale::count())->toBe(2)
        ->and($account->walk_marker)->not->toBeNull()
        ->and($account->watermark)->toBeNull()
        ->and($account->backfilled_at)->toBeNull();

    ($this->sync)();

    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(4) // page 1, failed page 2, then pages 2 and 3
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00');
});

it('backfills every page, then advances the watermark and marks the backfill done', function () {
    sixSalesOnThreePages($this->api);

    $run = ($this->sync)();

    $account = $this->account->fresh();
    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(3)
        ->and($account->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00')
        ->and([$account->walk_from, $account->walk_marker])->toBe([null, null])
        ->and($account->backfilled_at)->not->toBeNull()
        ->and($run?->kind)->toBe(SyncKind::Backfill)
        ->and($run?->outcome)->toBe(RunOutcome::Succeeded)
        ->and([$run?->requests, $run?->credits_used, $run?->rows_upserted])->toBe([3, 3, 6]);
});

it('is repeatable: a second run stores nothing new and pays for one page', function () {
    sixSalesOnThreePages($this->api);

    ($this->sync)();
    ($this->sync)();

    expect(Sale::count())->toBe(6)
        ->and((int) Sale::sum('gross_cents'))->toBe(21000)
        ->and($this->api->transactionRequests)->toBe(4);
});

it('never moves the watermark on a failed run', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 08:00:00+00']);
    $this->api->addSale('acct_a', 'late', '2026-12-11 14:00');
    $this->api->failNextTransactions('acct_a', new TransientApiException('timeout'));

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class)
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T08:00:00+00:00');
});

it('catches up after hours of downtime from the old watermark minus the overlap', function () {
    $this->account->update(['backfilled_at' => now()->subDays(2), 'watermark' => '2026-12-11 08:00:00+00']);
    foreach (['2026-12-11 07:00', '2026-12-11 09:00', '2026-12-11 11:30', '2026-12-11 14:45'] as $i => $soldAt) {
        $this->api->addSale('acct_a', "gap{$i}", $soldAt);
    }

    ($this->sync)();

    expect(Sale::query()->orderBy('external_id')->pluck('external_id')->all())->toBe(['gap0', 'gap1', 'gap2', 'gap3'])
        ->and($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T14:45:00+00:00');
});

it('updates a stored sale whose status changed and clears the report cache', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 14:00:00+00']);
    $this->api->addSale('acct_a', 'tx', '2026-12-11 13:00', status: 'loading');
    ($this->sync)();
    $this->api->setStatus('acct_a', 'tx', 'undo');
    app(ReportCache::class)->remember(fn () => 'stale report');

    ($this->sync)();

    expect(Sale::count())->toBe(1)
        ->and(Sale::sole()->status)->toBe('undo')
        ->and(app(ReportCache::class)->remember(fn () => 'fresh report'))->toBe('fresh report');
});

it('leaves the watermark alone when an incremental run finds nothing', function () {
    $this->account->update(['backfilled_at' => now()->subDay(), 'watermark' => '2026-12-11 08:00:00+00']);

    ($this->sync)();

    expect($this->account->fresh()->watermark?->toIso8601String())->toBe('2026-12-11T08:00:00+00:00')
        ->and($this->api->transactionRequests)->toBe(1);
});

it('stops with an error instead of looping when the page cursor does not move', function () {
    foreach (['a', 'b', 'c'] as $id) {
        $this->api->addSale('acct_a', $id, '2026-12-11 14:00:00');
    }

    expect(fn () => ($this->sync)())->toThrow(FansApiException::class, 'Pagination stalled')
        ->and($this->api->transactionRequests)->toBe(2)
        ->and(SyncRun::sole()->requests)->toBe(2); // the stalled page was paid for too
});

it('commits the analytics snapshot when a fresh walk succeeds', function () {
    $this->api->addSale('acct_a', 'tx', '2026-12-11 13:00');

    ($this->sync)(SyncKind::Incremental, $this->snapshot);

    expect($this->account->fresh()->analytics_snapshot)->toBe($this->snapshot->toArray());
});

it('does not commit the snapshot when the run resumed an interrupted walk', function () {
    sixSalesOnThreePages($this->api);
    $this->api->failNextTransactions('acct_a', new TransientApiException('502'), afterPages: 1);
    rescue(fn () => ($this->sync)(), report: false);

    ($this->sync)(SyncKind::Incremental, $this->snapshot);

    expect($this->account->fresh()->analytics_snapshot)->toBeNull();
});

it('returns nothing for an account that no longer exists', function () {
    expect(app(AccountSyncService::class)->sync(999_999, SyncKind::Incremental))->toBeNull();
});
