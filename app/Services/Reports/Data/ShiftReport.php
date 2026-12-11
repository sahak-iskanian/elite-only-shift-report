<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\ReportWindow;

final readonly class ShiftReport
{
    /** @param list<CurrencyReport> $currencies */
    public function __construct(
        public ReportWindow $window,
        public string $timezone,
        public array $currencies,
        public SyncHealth $sync,
    ) {}
}
