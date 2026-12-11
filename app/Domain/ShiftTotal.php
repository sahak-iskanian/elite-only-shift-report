<?php

declare(strict_types=1);

namespace App\Domain;

/** One grouped row of the report query. */
final readonly class ShiftTotal
{
    public function __construct(
        public int $accountId,
        public Shift $shift,
        public SaleCategory $category,
        public string $currency,
        public int $grossCents,
        public int $netCents,
        public int $sales,
    ) {}
}
