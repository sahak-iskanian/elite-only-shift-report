<?php

declare(strict_types=1);

use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Models\Account;
use App\Models\Sale;

it('stores a sale with its shift slot, in UTC, with typed attributes', function () {
    $sale = Sale::factory()->soldAt('2026-12-12 02:30:00')->create()->fresh();

    expect($sale->shift)->toBe(Shift::Three)
        ->and($sale->shift_date->format('Y-m-d'))->toBe('2026-12-11')
        ->and($sale->sold_at->utc()->toIso8601String())->toBe('2026-12-12T02:30:00+00:00')
        ->and($sale->category)->toBe(SaleCategory::PpvMessages)
        ->and($sale->gross_cents)->toBeInt();
});

it('removes an account\'s sales with the account', function () {
    $account = Account::factory()->create();
    Sale::factory()->for($account)->count(2)->create();

    $account->delete();

    expect(Sale::count())->toBe(0);
});
