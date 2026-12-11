<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Sale;
use App\Repositories\SaleRepository;

beforeEach(function () {
    $this->repo = app(SaleRepository::class);
    $this->row = fn (Account $account, string $id, string $status = 'loading') => [
        'account_id' => $account->id,
        'external_id' => $id,
        'gross_cents' => 3000,
        'net_cents' => 2400,
        'fee_cents' => 600,
        'vat_cents' => 633,
        'tax_cents' => 0,
        'currency' => 'USD',
        'type' => 'message',
        'category' => 'ppv_messages',
        'status' => $status,
        'sold_at' => '2026-12-11 09:01:41+00:00',
        'shift_date' => '2026-12-10',
        'shift' => 3,
    ];
});

it('stores a sale once however many times it is written', function () {
    $account = Account::factory()->create();
    $rows = [($this->row)($account, 'tx1'), ($this->row)($account, 'tx2')];

    expect($this->repo->upsert($rows))->toBe(2);
    $this->repo->upsert($rows);

    expect(Sale::count())->toBe(2);
});

it('updates a stored sale whose status changed', function () {
    $account = Account::factory()->create();
    $this->repo->upsert([($this->row)($account, 'tx1', 'loading')]);

    $this->repo->upsert([($this->row)($account, 'tx1', 'undo')]);

    expect(Sale::count())->toBe(1)->and(Sale::sole()->status)->toBe('undo');
});

it('lets two accounts hold the same transaction id', function () {
    [$a, $b] = Account::factory()->count(2)->create();

    $this->repo->upsert([($this->row)($a, 'same'), ($this->row)($b, 'same')]);

    expect(Sale::count())->toBe(2);
});

it('accepts a batch that repeats one id, keeping the last copy', function () {
    $account = Account::factory()->create();

    $this->repo->upsert([($this->row)($account, 'tx1', 'loading'), ($this->row)($account, 'tx1', 'done')]);

    expect(Sale::sole()->status)->toBe('done');
});

it('does nothing for an empty batch', function () {
    expect($this->repo->upsert([]))->toBe(0);
});
