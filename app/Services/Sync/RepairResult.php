<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\DateRange;

/** What one drift check found: accounts re-read, flagged, or left for later; or why it could not check. */
final readonly class RepairResult
{
    /**
     * @param  list<string>  $queued
     * @param  list<string>  $flagged
     * @param  list<string>  $waiting
     */
    public function __construct(
        public DateRange $range,
        public int $accountsChecked,
        public array $queued,
        public array $flagged,
        public array $waiting,
        public ?string $failure = null,
    ) {}
}
