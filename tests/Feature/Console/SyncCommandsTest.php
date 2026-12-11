<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\Jobs\SyncAccountSalesJob;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea');
    $this->api->addSale('acct_a', 'a1', '2026-12-11 14:00')->addSale('acct_b', 'b1', '2026-12-10 20:00');
});

it('loads the accounts and backfills them on the first run', function () {
    $this->artisan('sales:sync')->expectsOutput('2 account(s) queued for sync.')->assertSuccessful();

    expect(Account::count())->toBe(2)->and(Sale::count())->toBe(2);
});

it('costs no paid request on a quiet cycle', function () {
    $this->artisan('sales:sync');
    $paid = $this->api->transactionRequests;

    $this->artisan('sales:sync')->expectsOutput('0 account(s) queued for sync.')->assertSuccessful();

    expect($this->api->transactionRequests)->toBe($paid);
});

it('queues one account by hand', function () {
    $this->artisan('sales:sync');
    Queue::fake();

    $this->artisan('sales:sync', ['--account' => 'acct_b', '--kind' => 'reconcile'])->assertSuccessful();

    Queue::assertPushed(SyncAccountSalesJob::class, fn (SyncAccountSalesJob $job) => $job->kind === SyncKind::Reconcile);
});

it('rejects an unknown account or kind', function () {
    $this->artisan('sales:sync');

    $this->artisan('sales:sync', ['--account' => 'acct_a', '--kind' => 'detect'])->assertFailed();
    $this->artisan('sales:sync', ['--account' => 'acct_missing'])->assertFailed();
});

it('clears an out-of-credits pause with --resume', function () {
    app(SyncPause::class)->pause();

    $this->artisan('sales:sync', ['--resume' => true])->assertSuccessful();

    expect(app(SyncPause::class)->isPaused())->toBeFalse()->and(Sale::count())->toBe(2);
});

it('refreshes the account list', function () {
    $this->artisan('accounts:refresh')->expectsOutput('Refreshed 2 accounts.')->assertSuccessful();
});

it('schedules the sync every 15 minutes and the account refresh daily', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('*/15 * * * *')
        ->expectsOutputToContain('sales:sync')
        ->expectsOutputToContain('accounts:refresh')
        ->assertSuccessful();
});
