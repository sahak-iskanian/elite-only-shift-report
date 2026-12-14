<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use Carbon\CarbonImmutable;

final readonly class SyncHealth
{
    public function __construct(
        public ?CarbonImmutable $lastSyncedAt,
        public bool $isStale,
        public ?CarbonImmutable $pausedUntil,
        public int $failingAccounts,
        public int $requests24h,
        public int $credits24h,
        // False without a fansapi key: nothing syncs, so the data is demo data and never "stale".
        public bool $syncEnabled = true,
    ) {}
}
