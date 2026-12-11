<?php

declare(strict_types=1);

use App\Domain\ReportWindow;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Models\Sale;
use App\Repositories\SaleRepository;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->window = new ReportWindow('2026-11-12', '2026-12-11', CarbonImmutable::parse('2026-11-12 10:00:00', 'UTC'));
    $this->ava = Account::factory()->create();
    $this->lines = fn () => array_map(
        fn (ShiftTotal $t) => implode('|', [$t->accountId === $this->ava->id ? 'ava' : $t->accountId, $t->shift->value, $t->category->value, $t->currency, $t->grossCents, $t->netCents, $t->sales]),
        app(SaleRepository::class)->shiftTotals($this->window),
    );
});

it('sums gross, net and sales per account, shift, category and currency', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000, 800)->ofType('tip')->create();      // 06:00 New York
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 12:00:00')->gross(500, 400)->ofType('tip')->create();       // 07:00
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 19:00:00')->gross(2000, 1600)->ofType('message')->create(); // 14:00

    expect(($this->lines)())->toBe(['ava|1|tips|USD|1500|1200|2', 'ava|2|ppv_messages|USD|2000|1600|1']);
});

it('includes the first shift date of the window and leaves out the night before it', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-11-12 10:00:00')->gross(100)->create(); // 05:00 New York, 11-12
    Sale::factory()->for($this->ava)->soldAt('2026-11-12 09:59:59')->gross(999)->create(); // 04:59:59, shift date 11-11

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|USD|100|80|1']);
});

it('leaves reversed sales out and counts unknown statuses', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000)->create(['status' => 'undo']);
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:30:00')->gross(300)->create(['status' => 'pending_review']);

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|USD|300|240|1']);
});

it('ignores accounts that are out of scope', function () {
    Sale::factory()->for(Account::factory()->create(['in_scope' => false]))->soldAt('2026-12-11 11:00:00')->create();

    expect(($this->lines)())->toBe([]);
});

it('keeps currencies apart', function () {
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:00:00')->gross(1000)->create();
    Sale::factory()->for($this->ava)->soldAt('2026-12-11 11:30:00')->gross(1000)->create(['currency' => 'EUR']);

    expect(($this->lines)())->toBe(['ava|1|ppv_messages|EUR|1000|800|1', 'ava|1|ppv_messages|USD|1000|800|1']);
});
