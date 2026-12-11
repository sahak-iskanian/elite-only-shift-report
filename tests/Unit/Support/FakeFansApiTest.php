<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\TransactionData;
use App\FansApi\Exceptions\TransientApiException;
use Carbon\CarbonImmutable;
use Tests\Support\FakeFansApi;

beforeEach(function () {
    $this->from = CarbonImmutable::parse('2026-12-01', 'UTC');
    $this->ids = fn (array $items) => array_map(fn (TransactionData $sale) => $sale->externalId, $items);
});

it('pages newest first with an inclusive timestamp cursor, like the live API', function () {
    $api = (new FakeFansApi)
        ->addSale('a', 'old', '2026-12-09 10:00')
        ->addSale('a', 'mid', '2026-12-10 10:00')
        ->addSale('a', 'new', '2026-12-11 10:00');

    $first = $api->transactions('a', $this->from, null);
    $second = $api->transactions('a', $this->from, $first->nextMarker);

    expect(($this->ids)($first->items))->toBe(['new', 'mid'])
        ->and($first->hasMore)->toBeTrue()
        ->and(($this->ids)($second->items))->toBe(['old'])
        ->and($second->hasMore)->toBeFalse()
        ->and($api->transactionRequests)->toBe(2);
});

it('returns nothing older than the start date', function () {
    $api = (new FakeFansApi)->addSale('a', 'old', '2026-11-30 23:59')->addSale('a', 'in', '2026-12-01 00:00');

    expect(($this->ids)($api->transactions('a', $this->from, null)->items))->toBe(['in']);
});

it('fails the chosen call and then recovers', function () {
    $api = (new FakeFansApi)
        ->addSale('a', 'x', '2026-12-11 10:00')
        ->failNextTransactions('a', new TransientApiException('502'), afterPages: 1);

    $api->transactions('a', $this->from, null);

    expect(fn () => $api->transactions('a', $this->from, null))->toThrow(TransientApiException::class)
        ->and($api->transactions('a', $this->from, null)->items)->toHaveCount(1);
});

it('computes its analytics from its own sales, reversals included', function () {
    $api = (new FakeFansApi)
        ->addSale('a', 'x', '2026-12-11 10:00', grossCents: 1000)
        ->addSale('a', 'y', '2026-12-11 11:00', grossCents: 500, status: 'undo')
        ->addSale('b', 'z', '2026-12-11 12:00', grossCents: 700, type: 'tip');
    $range = new DateRange('2026-12-01', '2026-12-31');

    $team = $api->summary(['a', 'b'], $range);
    $perAccount = $api->summaries(['a', 'b'], $range);

    expect([$team->succeeded, $team->refunded, $team->grossCents])->toBe([2, 1, 2200])
        ->and($perAccount['a']->grossCents)->toBe(1500)
        ->and($api->totalsByType('a', $range)['message']->sales)->toBe(2)
        ->and($api->analyticsRequests)->toBe(4);
});
