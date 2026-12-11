<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

final readonly class ModelRow
{
    /** @param array<int, Totals> $shifts keyed by shift number */
    public function __construct(
        public int $accountId,
        public string $name,
        public array $shifts,
        public Totals $total,
        public bool $hasSyncError,
    ) {}
}
