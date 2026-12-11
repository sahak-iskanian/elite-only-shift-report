<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Models\Sale;
use App\Services\Verification\SalesVerificationService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));
    fakeFansApi()->addAccount('acct_a', 'Ava')
        ->addSale('acct_a', 'a1', '2026-12-05 12:00', grossCents: 1000)
        ->addSale('acct_a', 'a2', '2026-12-06 12:00', grossCents: 2000, type: 'tip', status: 'undo')
        ->addSale('acct_a', 'today', '2026-12-11 12:00', grossCents: 500);
    $this->artisan('sales:sync');
});

it('checks only whole UTC days the stored data fully covers', function () {
    expect(app(SalesVerificationService::class)->completeDays(now()))->toEqual(new DateRange('2026-11-13', '2026-12-10'));
});

it('reports a match when stored totals equal the free analytics, reversed sales included', function () {
    $this->artisan('sales:verify')
        ->expectsOutput('All 1 account(s) match the fansapi analytics for 2026-11-13 to 2026-12-10.')
        ->assertSuccessful();
});

it('lists the account and type that differ', function () {
    Sale::query()->where('external_id', 'a2')->delete();

    $this->artisan('sales:verify')
        ->expectsTable(['Account', 'Type', 'Stored (sales / gross)', 'fansapi (sales / gross)'], [['Ava', 'tip', '0 / 0.00', '1 / 20.00']])
        ->assertFailed();
});
