<?php

declare(strict_types=1);

use App\FansApi\Data\TransactionData;
use App\FansApi\Data\TransactionPage;
use App\Models\Account;
use App\Services\Sync\SaleRowMapper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Support\Fixture;

it('turns a transaction into a sale row with its shift slot and category', function () {
    $account = Account::factory()->make(['id' => 7]);
    $transaction = TransactionPage::fromApi(Fixture::json('transactions-page'))->items[0];

    expect(app(SaleRowMapper::class)->rows($account, [$transaction]))->toBe([[
        'account_id' => 7,
        'external_id' => '00000000000000000000000000000001',
        'gross_cents' => 3000,
        'net_cents' => 2400,
        'fee_cents' => 600,
        'vat_cents' => 633,
        'tax_cents' => 0,
        'currency' => 'USD',
        'type' => 'message',
        'category' => 'ppv_messages',
        'status' => 'loading',
        'sold_at' => '2026-12-11 09:01:41+00:00',
        'shift_date' => '2026-12-10',
        'shift' => 3,
    ]]);
});

it('keeps a sale with an unknown status and logs that status once', function () {
    Log::spy();
    $sale = new TransactionData('x', 100, 80, 20, 0, 0, 'USD', 'tip', 'pending_review', CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'));

    $rows = app(SaleRowMapper::class)->rows(Account::factory()->make(['id' => 7]), [$sale, $sale]);

    expect($rows)->toHaveCount(2);
    Log::shouldHaveReceived('warning')->once()->with('fansapi.unknown_status', ['status' => 'pending_review']);
});
