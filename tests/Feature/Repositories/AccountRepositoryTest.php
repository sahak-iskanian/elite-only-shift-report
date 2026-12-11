<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\Models\Account;
use App\Repositories\AccountRepository;
use Carbon\CarbonImmutable;

beforeEach(fn () => $this->repo = app(AccountRepository::class));

it('lists syncable accounts: in scope and authenticated, by id', function () {
    $first = Account::factory()->create();
    Account::factory()->create(['in_scope' => false]);
    Account::factory()->create(['is_authenticated' => false]);
    $second = Account::factory()->create();

    expect($this->repo->syncable()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('lists in-scope accounts by name for the report', function () {
    Account::factory()->create(['display_name' => 'Zoe']);
    Account::factory()->create(['display_name' => 'Ava', 'is_authenticated' => false]);
    Account::factory()->create(['display_name' => 'Out', 'in_scope' => false]);

    expect($this->repo->inScope()->pluck('display_name')->all())->toBe(['Ava', 'Zoe']);
});

it('finds accounts by external id and knows whether any exist', function () {
    expect($this->repo->any())->toBeFalse();

    $account = Account::factory()->create(['external_id' => 'acct_a']);

    expect($this->repo->any())->toBeTrue()
        ->and($this->repo->findByExternalId('acct_a')?->id)->toBe($account->id)
        ->and($this->repo->findByExternalId('acct_missing'))->toBeNull();
});

it('applies the directory: names, authentication, allow-list and removed accounts', function () {
    Account::factory()->create(['external_id' => 'acct_gone', 'display_name' => 'Gone']);
    Account::factory()->create(['external_id' => 'acct_a', 'display_name' => 'Old name']);

    $this->repo->syncDirectory([
        new AccountData('acct_a', 'Ava', true),
        new AccountData('acct_b', 'Bea', false),
        new AccountData('acct_c', 'Cleo', true),
    ], ['acct_a', 'acct_b']);

    $lines = Account::query()->orderBy('external_id')->get()
        ->map(fn (Account $a) => sprintf('%s|%s|%d|%d', $a->external_id, $a->display_name, $a->is_authenticated, $a->in_scope))
        ->all();

    expect($lines)->toBe(['acct_a|Ava|1|1', 'acct_b|Bea|0|1', 'acct_c|Cleo|1|0', 'acct_gone|Gone|1|0']);
});

it('keeps the newest sale seen across the pages of a walk', function () {
    $account = Account::factory()->create();
    $from = CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC');

    $this->repo->saveWalkProgress($account, $from, 1796900000, CarbonImmutable::parse('2026-12-11 14:00:00', 'UTC'));
    $this->repo->saveWalkProgress($account, $from, null, CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));

    $account->refresh();
    expect($account->walk_from?->toIso8601String())->toBe('2026-11-12T10:00:00+00:00')
        ->and($account->walk_marker)->toBeNull()
        ->and($account->walk_newest_at?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00');
});

it('completes a walk: watermark only forward, walk cleared, backfill stamped once, snapshot stored', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    $account = Account::factory()->create([
        'watermark' => '2026-12-11 12:00:00+00',
        'walk_from' => '2026-12-11 10:00:00+00',
        'walk_marker' => 123,
        'walk_newest_at' => '2026-12-11 11:00:00+00',
        'backfilled_at' => '2026-12-01 00:00:00+00',
        'last_error' => 'fansapi returned 502',
    ]);
    $snapshot = new AnalyticsSummary(new DateRange('2026-11-12', '2027-01-10'), 1, 0, 0, 1000, 800);

    $this->repo->completeWalk($account, now(), $snapshot);

    $account->refresh();
    expect($account->watermark?->toIso8601String())->toBe('2026-12-11T12:00:00+00:00')
        ->and([$account->walk_from, $account->walk_marker, $account->walk_newest_at])->toBe([null, null, null])
        ->and($account->backfilled_at?->toIso8601String())->toBe('2026-12-01T00:00:00+00:00')
        ->and($account->last_synced_at?->toIso8601String())->toBe('2026-12-11T15:00:00+00:00')
        ->and($account->last_error)->toBeNull()
        ->and($account->analytics_snapshot)->toBe($snapshot->toArray());
});

it('moves the watermark to the newest sale of the walk and keeps the old snapshot when none is given', function () {
    $account = Account::factory()->create([
        'watermark' => '2026-12-11 08:00:00+00',
        'walk_newest_at' => '2026-12-11 14:00:00+00',
        'analytics_snapshot' => ['kept' => true],
    ]);

    $this->repo->completeWalk($account, now(), null);

    $account->refresh();
    expect($account->watermark?->toIso8601String())->toBe('2026-12-11T14:00:00+00:00')
        ->and($account->backfilled_at)->not->toBeNull()
        ->and($account->analytics_snapshot)->toBe(['kept' => true]);
});

it('records errors and lost authentication', function () {
    $account = Account::factory()->create();

    $this->repo->recordError($account, 'fansapi returned 502');
    expect($account->fresh()->last_error)->toBe('fansapi returned 502');

    $this->repo->markUnauthenticated($account, 'Account acct_x needs re-authentication');
    expect($account->fresh()->is_authenticated)->toBeFalse()
        ->and($account->fresh()->last_error)->toBe('Account acct_x needs re-authentication');
});
