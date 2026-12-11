<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\ShiftClock;
use App\Enums\SyncKind;
use App\Models\Account;
use Carbon\CarbonImmutable;

/** Where a walk starts (KTD1): one rule for backfill, incremental and reconcile. */
final class SyncWindowResolver
{
    public function __construct(private readonly ShiftClock $clock) {}

    public function startFor(Account $account, SyncKind $kind, CarbonImmutable $now): CarbonImmutable
    {
        $windowStart = $this->clock->window($now, config()->integer('fansapi.report_days'))->startsAt;

        $wanted = $kind === SyncKind::Incremental && $account->watermark !== null
            ? $windowStart->max($account->watermark->subMinutes(config()->integer('fansapi.overlap_minutes')))
            : $windowStart;

        // Resuming an interrupted walk: never start later than that walk did.
        return $account->walk_from !== null && $account->walk_from->lt($wanted) ? $account->walk_from : $wanted;
    }
}
