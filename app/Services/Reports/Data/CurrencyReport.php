<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\Shift;

/** The report for one currency; amounts in different currencies are never added (R7). */
final readonly class CurrencyReport
{
    /**
     * @param  list<ModelRow>  $models
     * @param  array<int, Totals>  $shiftTotals  keyed by shift number
     * @param  list<Shift>  $mostProfitable  empty when nothing sold; several when tied
     */
    public function __construct(
        public string $currency,
        public array $models,
        public array $shiftTotals,
        public Totals $total,
        public array $mostProfitable,
    ) {}
}
