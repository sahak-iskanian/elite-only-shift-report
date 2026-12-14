<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\SyncKind;
use App\Jobs\SyncAccountSalesJob;
use App\Repositories\AccountRepository;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Entry point of a sync cycle: detection decides, this queues. */
final class SalesSyncService
{
    public function __construct(
        private readonly ChangeDetectionService $detector,
        private readonly AccountDirectoryService $directory,
        private readonly AccountRepository $accounts,
        private readonly SyncPause $pause,
    ) {}

    /** @return int accounts queued */
    public function queueChangedAccounts(CarbonImmutable $now): int
    {
        if (! $this->accounts->any()) {
            $this->directory->refresh();
        }

        $requests = $this->detector->detect($now);

        // Marked before dispatch: a fast worker may finish (and clear the mark) before dispatch returns.
        $this->accounts->markSyncRequested(array_map(fn (SyncRequest $request): int => $request->accountId, $requests), $now);

        foreach ($requests as $request) {
            SyncAccountSalesJob::dispatch($request->accountId, $request->kind, $request->snapshot);
        }

        return count($requests);
    }

    public function queueAccount(string $externalId, SyncKind $kind): void
    {
        $account = $this->accounts->findByExternalId($externalId)
            ?? throw new InvalidArgumentException("Unknown account [{$externalId}]. Run accounts:refresh first.");

        $this->accounts->markSyncRequested([$account->id], now());
        SyncAccountSalesJob::dispatch($account->id, $kind);
    }

    public function resume(): void
    {
        $this->pause->resume();
    }
}
