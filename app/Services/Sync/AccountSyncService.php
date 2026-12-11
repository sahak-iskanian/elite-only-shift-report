<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Models\SyncRun;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Repositories\SyncRunRepository;
use App\Services\Reports\ReportCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Syncs one account (KTD1–KTD4): walks pages newest first down to the start instant, and saves
 * every page together with the walk position in one transaction, so a retry resumes at the failed page.
 */
final class AccountSyncService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly SyncRunRepository $runs,
        private readonly SyncWindowResolver $windows,
        private readonly SaleRowMapper $mapper,
        private readonly ReportCache $reportCache,
    ) {}

    /** @throws FansApiException */
    public function sync(int $accountId, SyncKind $kind, ?AnalyticsSummary $snapshot = null): ?SyncRun
    {
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            return null;
        }

        $kind = $account->backfilled_at === null ? SyncKind::Backfill : $kind;
        $run = $this->runs->start($account, $kind);

        // A resumed walk fetched its newest page before this snapshot was taken, so it cannot vouch for it.
        $commit = $account->walk_from === null ? $snapshot : null;

        $this->walk($account, $this->windows->startFor($account, $kind, now()), $run, $commit);

        $this->reportCache->forget();

        return $this->runs->finish($run, RunOutcome::Succeeded);
    }

    private function walk(Account $account, CarbonImmutable $from, SyncRun $run, ?AnalyticsSummary $snapshot): void
    {
        $marker = $account->walk_marker;

        do {
            $page = $this->api->transactions($account->external_id, $from, $marker);

            if ($page->hasMore && $page->nextMarker === $marker) {
                // The page was still fetched, and paid for.
                $this->runs->recordRequests($run, requests: 1, credits: $page->creditsUsed);

                throw new FansApiException("Pagination stalled for account {$account->external_id} at marker {$marker}");
            }

            DB::transaction(fn () => $this->savePage($account, $from, $page, $run, $snapshot));

            $marker = $page->nextMarker;
        } while ($page->hasMore);
    }

    private function savePage(Account $account, CarbonImmutable $from, TransactionPage $page, SyncRun $run, ?AnalyticsSummary $snapshot): void
    {
        $rows = $this->sales->upsert($this->mapper->rows($account, $page->items));
        $this->runs->recordRequests($run, requests: 1, credits: $page->creditsUsed, rows: $rows);
        $this->accounts->saveWalkProgress($account, $from, $page->hasMore ? $page->nextMarker : null, $page->newestSoldAt());

        if (! $page->hasMore) {
            $this->accounts->completeWalk($account, now(), $snapshot);
        }
    }
}
