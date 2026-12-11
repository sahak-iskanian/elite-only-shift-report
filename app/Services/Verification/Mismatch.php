<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\FansApi\Data\TypeTotals;

final readonly class Mismatch
{
    public function __construct(
        public string $account,
        public string $type,
        public TypeTotals $stored,
        public TypeTotals $reported,
    ) {}
}
