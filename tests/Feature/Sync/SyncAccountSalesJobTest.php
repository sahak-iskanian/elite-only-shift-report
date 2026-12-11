<?php

declare(strict_types=1);

use App\Enums\SyncKind;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Jobs\SyncAccountSalesJob;
use App\Models\Account;
use App\Models\Sale;
use App\Services\Sync\AccountSyncService;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->api = fakeFansApi();
    $this->account = Account::factory()->create(['external_id' => 'acct_a']);
    $this->job = (new SyncAccountSalesJob($this->account->id, SyncKind::Incremental))->withFakeQueueInteractions();
    $this->handle = fn () => $this->job->handle(app(AccountSyncService::class));
});

it('syncs the account', function () {
    $this->api->addSale('acct_a', 'tx', now()->subHour()->toDateTimeString());

    ($this->handle)();

    expect(Sale::count())->toBe(1);
    $this->job->assertNotFailed();
});

it('waits out a rate limit without counting a failure', function () {
    $this->api->failNextTransactions('acct_a', new RateLimitedException(30));

    ($this->handle)();

    $this->job->assertReleased(delay: 30);
});

it('fails at once when retrying cannot help', function () {
    $this->api->failNextTransactions('acct_a', TeamBlockedException::outOfCredits());

    ($this->handle)();

    $this->job->assertFailed();
});

it('rethrows transient errors so the queue retries them with growing delays', function () {
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502'));

    expect($this->handle)->toThrow(TransientApiException::class)
        ->and([$this->job->tries, $this->job->maxExceptions, $this->job->backoff()])->toBe([0, 3, [10, 60, 300]]);
});

it('keeps one job per account in the queue at a time', function () {
    Queue::fake();

    SyncAccountSalesJob::dispatch(1, SyncKind::Incremental);
    SyncAccountSalesJob::dispatch(1, SyncKind::Reconcile);
    SyncAccountSalesJob::dispatch(2, SyncKind::Incremental);

    Queue::assertPushed(SyncAccountSalesJob::class, 2);
});
