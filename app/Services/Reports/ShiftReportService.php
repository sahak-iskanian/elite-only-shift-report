<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Domain\ShiftClock;
use App\Enums\SyncKind;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Repositories\SyncRunRepository;
use App\Services\Reports\Data\ShiftReport;
use App\Services\Reports\Data\SyncHealth;
use App\Services\Sync\SyncPause;
use Carbon\CarbonImmutable;

final class ShiftReportService
{
    public function __construct(
        private readonly SaleRepository $sales,
        private readonly AccountRepository $accounts,
        private readonly SyncRunRepository $runs,
        private readonly ShiftClock $clock,
        private readonly SyncPause $pause,
        private readonly ShiftReportBuilder $builder,
        private readonly ReportCache $cache,
    ) {}

    /** The report the page shows, cached until the next sync or for a minute (KTD9). */
    public function current(): ShiftReport
    {
        return $this->cache->remember(fn () => $this->build(now()));
    }

    public function build(CarbonImmutable $now): ShiftReport
    {
        $window = $this->clock->window($now, config()->integer('fansapi.report_days'));
        $accounts = $this->accounts->inScope();

        return new ShiftReport(
            window: $window,
            timezone: config()->string('fansapi.timezone'),
            currencies: $this->builder->build($accounts, $this->sales->shiftTotals($window)),
            sync: $this->health($now, $accounts->whereNotNull('last_error')->count()),
        );
    }

    /** Freshness for R8: stale after 30 minutes without a successful cycle, or while paused. */
    private function health(CarbonImmutable $now, int $failingAccounts): SyncHealth
    {
        // Detection runs in the scheduler even when the queue workers are down, so its own time proves little.
        // The data is complete as of the last detection before the oldest change that is still waiting.
        $waiting = $this->accounts->waitingForSync();
        $lastSyncedAt = $waiting['since'] === null
            ? $this->runs->lastSuccessAt(SyncKind::Detect)
            : $this->runs->lastSuccessBefore(SyncKind::Detect, $waiting['since']);
        $pausedUntil = $this->pause->pausedUntil();
        $usage = $this->runs->usageSince($now->subDay());
        $staleBefore = $now->subMinutes(config()->integer('fansapi.stale_after_minutes'));
        $syncEnabled = filled(config('fansapi.key'));

        return new SyncHealth(
            lastSyncedAt: $lastSyncedAt,
            isStale: $syncEnabled && ($pausedUntil !== null || $lastSyncedAt === null || $lastSyncedAt->lt($staleBefore)),
            pausedUntil: $pausedUntil,
            failingAccounts: $failingAccounts,
            requests24h: $usage['requests'],
            credits24h: $usage['credits'],
            syncEnabled: $syncEnabled,
            waitingAccounts: $waiting['count'],
            waitingSince: $waiting['since'],
        );
    }
}
