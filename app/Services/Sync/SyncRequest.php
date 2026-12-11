<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;

/** One account to sync, how, and the analytics snapshot a successful sync may commit. */
final readonly class SyncRequest
{
    public function __construct(
        public int $accountId,
        public SyncKind $kind,
        public ?AnalyticsSummary $snapshot,
    ) {}
}
