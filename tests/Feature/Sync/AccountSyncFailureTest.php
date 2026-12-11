<?php

declare(strict_types=1);

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Exceptions\AccountUnauthenticatedException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Models\Account;
use App\Models\SyncRun;
use App\Services\Sync\AccountSyncService;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $this->api = fakeFansApi();
    $this->account = Account::factory()->backfilled()->create(['external_id' => 'acct_a', 'watermark' => '2026-12-11 08:00:00+00']);
    $this->sync = fn (?Account $account = null) => app(AccountSyncService::class)->sync(($account ?? $this->account)->id, SyncKind::Incremental);
    foreach (['2026-12-11 14:00', '2026-12-11 13:00', '2026-12-11 12:00'] as $i => $soldAt) {
        $this->api->addSale('acct_a', "tx{$i}", $soldAt);
    }
});

it('records a rate-limited run and keeps the walk position for the retry', function () {
    $this->api->failNextTransactions('acct_a', new RateLimitedException(30), afterPages: 1);

    expect(fn () => ($this->sync)())->toThrow(RateLimitedException::class);

    $account = $this->account->fresh();
    expect(SyncRun::sole()->outcome)->toBe(RunOutcome::RateLimited)
        ->and($account->walk_marker)->not->toBeNull()
        ->and($account->last_error)->toBeNull();
});

it('pauses all syncing when credits run out; later runs skip without a request', function () {
    $this->api->failNextTransactions('acct_a', TeamBlockedException::outOfCredits());

    expect(fn () => ($this->sync)())->toThrow(TeamBlockedException::class)
        ->and(app(SyncPause::class)->isPaused())->toBeTrue();

    $run = ($this->sync)(Account::factory()->backfilled()->create());

    expect($run?->outcome)->toBe(RunOutcome::Skipped)
        ->and($this->api->transactionRequests)->toBe(1);
});

it('marks an account that lost its session and skips it until it is authenticated again', function () {
    $this->api->failNextTransactions('acct_a', new AccountUnauthenticatedException('Account acct_a needs re-authentication in fansapi'));

    expect(fn () => ($this->sync)())->toThrow(AccountUnauthenticatedException::class);

    $account = $this->account->fresh();
    expect($account->is_authenticated)->toBeFalse()
        ->and($account->last_error)->toContain('re-authentication')
        ->and(($this->sync)()?->outcome)->toBe(RunOutcome::Skipped)
        ->and($this->api->transactionRequests)->toBe(1);
});

it('records a transient failure on the run and the account', function () {
    $this->api->failNextTransactions('acct_a', new TransientApiException('fansapi returned HTTP 502 for account acct_a'));

    expect(fn () => ($this->sync)())->toThrow(TransientApiException::class);

    expect(SyncRun::sole()->outcome)->toBe(RunOutcome::Failed)
        ->and(SyncRun::sole()->error)->toBe('fansapi returned HTTP 502 for account acct_a')
        ->and($this->account->fresh()->last_error)->toBe('fansapi returned HTTP 502 for account acct_a');
});

it('counts a failed request, and its credit only when fansapi charges for it', function (Throwable $failure, int $credits) {
    $this->api->failNextTransactions('acct_a', $failure);

    rescue(fn () => ($this->sync)(), report: false);

    expect([SyncRun::sole()->requests, SyncRun::sole()->credits_used])->toBe([1, $credits]);
})->with([
    'upstream error, charged' => [new TransientApiException('502'), 1],
    'session expired upstream, charged' => [new AccountUnauthenticatedException('expired'), 1],
    'fansapi rate limit, free' => [new RateLimitedException(30), 0],
    'out of credits, free' => [TeamBlockedException::outOfCredits(), 0],
]);
