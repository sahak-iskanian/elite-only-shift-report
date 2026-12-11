<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Domain\ShiftClock;
use App\Models\Account;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Sale> */
final class SaleFactory extends Factory
{
    protected $model = Sale::class;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'external_id' => Str::lower(Str::random(32)),
            'gross_cents' => 1000,
            'net_cents' => 800,
            'fee_cents' => 200,
            'vat_cents' => 0,
            'tax_cents' => 0,
            'currency' => 'USD',
            'type' => 'message',
            'category' => SaleCategory::PpvMessages,
            'status' => 'done',
            ...$this->slot(CarbonImmutable::now()->subHours(3)),
        ];
    }

    public function soldAt(string $utc): static
    {
        return $this->state(fn () => $this->slot(CarbonImmutable::parse($utc, 'UTC')));
    }

    public function gross(int $grossCents, ?int $netCents = null): static
    {
        $net = $netCents ?? intdiv($grossCents * 4, 5);

        return $this->state(['gross_cents' => $grossCents, 'net_cents' => $net, 'fee_cents' => $grossCents - $net]);
    }

    public function ofType(string $type): static
    {
        return $this->state(['type' => $type, 'category' => SaleCategory::fromApiType($type)]);
    }

    /** @return array{sold_at: CarbonImmutable, shift_date: string, shift: Shift} */
    private function slot(CarbonImmutable $instant): array
    {
        $slot = app(ShiftClock::class)->slotFor($instant);

        return ['sold_at' => $instant, 'shift_date' => $slot->date, 'shift' => $slot->shift];
    }
}
