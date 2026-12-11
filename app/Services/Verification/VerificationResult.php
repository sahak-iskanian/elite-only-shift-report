<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Domain\DateRange;

final readonly class VerificationResult
{
    /** @param list<Mismatch> $mismatches */
    public function __construct(
        public DateRange $range,
        public int $accountsChecked,
        public array $mismatches,
    ) {}
}
