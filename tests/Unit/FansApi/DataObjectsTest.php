<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionData;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\TransientApiException;
use Tests\Support\Fixture;

it('maps a transaction page to cents, UTC times, the cursor and the cost', function () {
    $page = TransactionPage::fromApi(Fixture::json('transactions-page'));
    $first = $page->items[0];

    expect($page->items)->toHaveCount(3)
        ->and($page->hasMore)->toBeTrue()
        ->and($page->nextMarker)->toBe(1796090000)
        ->and($page->creditsUsed)->toBe(1)
        ->and($page->newestSoldAt()?->toIso8601String())->toBe('2026-12-11T09:01:41+00:00')
        ->and([$first->externalId, $first->grossCents, $first->netCents, $first->feeCents, $first->vatCents])
        ->toBe(['00000000000000000000000000000001', 3000, 2400, 600, 633])
        ->and([$first->currency, $first->type, $first->status])->toBe(['USD', 'message', 'loading'])
        ->and($page->items[1]->grossCents)->toBe(1999);
});

it('tolerates missing optional fields and unknown extra fields', function () {
    $third = TransactionPage::fromApi(Fixture::json('transactions-page'))->items[2];

    expect([$third->vatCents, $third->taxCents, $third->status, $third->type])->toBe([0, 0, 'undo', 'new_subscription']);
});

it('keeps no fan data', function () {
    $encoded = json_encode(TransactionPage::fromApi(Fixture::json('transactions-page'))->items, JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain('FAN NAME')->not->toContain('u0000001')->not->toContain('onlyfans.com');
});

it('normalises sale times to UTC and finds the newest wherever it sits on the page', function () {
    $page = TransactionPage::fromApi(['data' => ['list' => [
        ['id' => 'a', 'createdAt' => '2026-12-11T04:01:41-05:00', 'amount' => 1],
        ['id' => 'b', 'createdAt' => '2026-12-11T10:00:00+00:00', 'amount' => 1],
    ], 'hasMore' => false, 'nextMarker' => null]]);

    expect($page->items[0]->soldAt->toIso8601String())->toBe('2026-12-11T09:01:41+00:00')
        ->and($page->newestSoldAt()?->toIso8601String())->toBe('2026-12-11T10:00:00+00:00');
});

it('skips list entries that are not transactions', function () {
    $page = TransactionPage::fromApi(['data' => ['list' => [
        'not a row', null, ['id' => 'a', 'createdAt' => '2026-12-11T10:00:00+00:00', 'amount' => 1],
    ], 'hasMore' => false, 'nextMarker' => null]]);

    expect($page->items)->toHaveCount(1)
        ->and($page->items[0]->externalId)->toBe('a');
});

it('rejects a transaction without an id or a time', function (array $item) {
    TransactionData::fromApi($item);
})->with([
    'no id' => [['createdAt' => '2026-12-11T09:01:41+00:00', 'amount' => 1]],
    'no createdAt' => [['id' => 'a', 'amount' => 1]],
])->throws(FansApiException::class, 'without an id or createdAt');

it('treats a body without a transaction list as a failed request, not a quiet account', function (array $body) {
    TransactionPage::fromApi($body);
})->with([
    'no data' => [['message' => 'Service unavailable']],
    'data is null' => [['data' => null]],
    'no list' => [['data' => ['hasMore' => false]]],
    'more pages but no marker' => [['data' => ['list' => [], 'hasMore' => true, 'nextMarker' => null]]],
])->throws(TransientApiException::class);

it('maps an empty page', function () {
    $page = TransactionPage::fromApi(Fixture::json('transactions-empty'));

    expect($page->items)->toBe([])
        ->and($page->hasMore)->toBeFalse()
        ->and($page->nextMarker)->toBeNull()
        ->and($page->newestSoldAt())->toBeNull();
});

it('maps accounts without their email', function () {
    $accounts = array_map(AccountData::fromApi(...), Fixture::json('accounts'));

    expect($accounts)->toEqual([
        new AccountData('acct_00000000000000000000000000000001', 'Model One', true),
        new AccountData('acct_00000000000000000000000000000002', 'Model Two', false),
    ]);
});

it('maps the free summary and compares snapshots', function () {
    $range = new DateRange('2026-11-12', '2027-01-10');
    $summary = AnalyticsSummary::fromApi(Fixture::json('summary')['data'], $range);

    expect([$summary->succeeded, $summary->refunded, $summary->disputed, $summary->grossCents, $summary->netCents])
        ->toBe([207, 9, 25, 964233, 771385])
        ->and(AnalyticsSummary::fromArray($summary->toArray()))->toEqual($summary)
        ->and($summary->salesDiffer(AnalyticsSummary::fromArray($summary->toArray())))->toBeFalse();

    $refunded = new AnalyticsSummary($range, 206, 10, 25, 964233, 771385);
    $newSale = new AnalyticsSummary($range, 207, 9, 25, 965233, 772185);
    $paidOut = new AnalyticsSummary($range, 208, 9, 25, 964233, 771385);
    $nextDay = new AnalyticsSummary(new DateRange('2026-11-13', '2027-01-11'), 207, 9, 25, 964233, 771385);

    expect($summary->reversalsDiffer($refunded))->toBeTrue()
        ->and($summary->reversalsDiffer($newSale))->toBeFalse()
        ->and($summary->salesDiffer($newSale))->toBeTrue()
        ->and($summary->salesDiffer($refunded))->toBeTrue()
        ->and($summary->salesDiffer($paidOut))->toBeFalse()
        ->and($summary->salesDiffer($nextDay))->toBeTrue()
        ->and(AnalyticsSummary::sum($range, [$summary, $newSale])->toArray())->toBe([
            'from' => '2026-11-12', 'to' => '2027-01-10', 'succeeded' => 414, 'refunded' => 18,
            'disputed' => 50, 'gross_cents' => 1929466, 'net_cents' => 1543570,
        ]);
});

it('maps totals per transaction type', function () {
    $tip = TypeTotals::fromApi(Fixture::json('by-type')['data']['tip']);

    expect($tip)->toEqual(new TypeTotals(11, 16300, 13040))
        ->and($tip->equals(new TypeTotals(11, 16300, 13040)))->toBeTrue()
        ->and($tip->equals(new TypeTotals(10, 16300, 13040)))->toBeFalse();
});
