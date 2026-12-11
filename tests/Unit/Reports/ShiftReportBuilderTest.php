<?php

declare(strict_types=1);

use App\Domain\ReportWindow;
use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\Data\ShiftReport;
use App\Services\Reports\Data\SyncHealth;
use App\Services\Reports\ShiftReportBuilder;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->accounts = collect([
        Account::factory()->make(['id' => 1, 'display_name' => 'Ava']),
        Account::factory()->make(['id' => 2, 'display_name' => 'Bea', 'last_error' => 'fansapi returned HTTP 502']),
    ]);
    $this->cell = fn (int $account, int $shift, string $category, int $gross, int $net, int $sales = 1, string $currency = 'USD') => new ShiftTotal($account, Shift::from($shift), SaleCategory::from($category), $currency, $gross, $net, $sales);
    $this->build = fn (array $cells) => (new ShiftReportBuilder)->build($this->accounts, $cells);
});

it('totals each model per shift and each shift across models', function () {
    [$usd] = ($this->build)([
        ($this->cell)(1, 1, 'tips', 1000, 800),
        ($this->cell)(1, 2, 'ppv_messages', 3000, 2400, 2),
        ($this->cell)(2, 2, 'tips', 500, 400),
        ($this->cell)(2, 3, 'subscriptions', 999, 799),
    ]);

    expect($usd->currency)->toBe('USD')
        ->and($usd->models[0]->name)->toBe('Ava')
        ->and($usd->models[0]->shifts[2]->gross())->toBe(3000)
        ->and([$usd->models[0]->total->gross(), $usd->models[0]->total->sales()])->toBe([4000, 3])
        ->and([$usd->shiftTotals[2]->gross(), $usd->shiftTotals[2]->net()])->toBe([3500, 2800])
        ->and($usd->total->gross())->toBe(5499)
        ->and($usd->mostProfitable)->toBe([Shift::Two]);
});

it('shows a model with no sales, with zeros', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800)]);

    expect($usd->models[1]->name)->toBe('Bea')
        ->and($usd->models[1]->total->gross())->toBe(0)
        ->and($usd->models[1]->shifts[3]->sales())->toBe(0);
});

it('breaks a tie on gross with net', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800), ($this->cell)(1, 3, 'tips', 1000, 850)]);

    expect($usd->mostProfitable)->toBe([Shift::Three]);
});

it('names every shift still tied on gross and net', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800), ($this->cell)(2, 2, 'tips', 1000, 800)]);

    expect($usd->mostProfitable)->toBe([Shift::One, Shift::Two]);
});

it('names no winner when nothing sold', function () {
    $reports = ($this->build)([]);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->currency)->toBe('USD')
        ->and($reports[0]->mostProfitable)->toBe([])
        ->and($reports[0]->models)->toHaveCount(2);
});

it('reports each currency on its own', function () {
    $reports = ($this->build)([
        ($this->cell)(1, 1, 'tips', 1000, 800, currency: 'USD'),
        ($this->cell)(1, 1, 'tips', 700, 560, currency: 'EUR'),
    ]);

    expect(array_map(fn (CurrencyReport $r) => [$r->currency, $r->total->gross()], $reports))->toBe([['EUR', 700], ['USD', 1000]]);
});

it('keeps category totals in step with shift totals', function () {
    [$usd] = ($this->build)([
        ($this->cell)(1, 2, 'tips', 500, 400),
        ($this->cell)(1, 2, 'ppv_messages', 3000, 2400),
        ($this->cell)(2, 2, 'other', 100, 80),
    ]);
    $categories = $usd->shiftTotals[2]->categories();

    expect(array_sum(array_column($categories, 'gross')))->toBe($usd->shiftTotals[2]->gross())
        ->and(array_keys($categories))->toBe(['subscriptions', 'tips', 'ppv_messages', 'other'])
        ->and($categories['subscriptions'])->toBe(['gross' => 0, 'net' => 0, 'sales' => 0]);
});

it('flags models whose last sync failed', function () {
    [$usd] = ($this->build)([]);

    expect([$usd->models[0]->hasSyncError, $usd->models[1]->hasSyncError])->toBe([false, true]);
});

it('picks the winner when the first shift sold nothing', function () {
    [$usd] = ($this->build)([($this->cell)(1, 2, 'tips', 500, 400)]);

    expect($usd->mostProfitable)->toBe([Shift::Two]);
});

it('shows a model that sold only in another currency with zeros in this one', function () {
    [$eur, $usd] = ($this->build)([
        ($this->cell)(1, 1, 'tips', 1000, 800, currency: 'USD'),
        ($this->cell)(2, 1, 'tips', 700, 560, currency: 'EUR'),
    ]);

    expect([$eur->models[0]->total->gross(), $eur->models[1]->total->gross()])->toBe([0, 700])
        ->and([$usd->models[0]->total->gross(), $usd->models[1]->total->gross()])->toBe([1000, 0]);
});

it('leaves out rows of accounts it was not given, so model rows always add up to the shift totals', function () {
    [$usd] = ($this->build)([($this->cell)(1, 1, 'tips', 1000, 800), ($this->cell)(99, 1, 'tips', 5000, 4000)]);

    expect($usd->shiftTotals[1]->gross())->toBe(1000)->and($usd->total->gross())->toBe(1000);
});

it('survives the cache store, which only unserializes allowed classes', function () {
    $report = new ShiftReport(
        new ReportWindow('2026-11-12', '2026-12-11', CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC')),
        'America/New_York',
        ($this->build)([($this->cell)(1, 2, 'tips', 500, 400)]),
        new SyncHealth(CarbonImmutable::parse('2026-12-11 14:50:00', 'UTC'), false, null, 1, 12, 3),
    );

    $restored = unserialize(serialize($report), ['allowed_classes' => config('cache.serializable_classes')]);

    expect($restored)->toBeInstanceOf(ShiftReport::class)
        ->and($restored->currencies[0]->shiftTotals[2]->gross())->toBe(500)
        ->and($restored->currencies[0]->mostProfitable)->toBe([Shift::Two])
        ->and($restored->sync->lastSyncedAt?->toIso8601String())->toBe('2026-12-11T14:50:00+00:00');
});
