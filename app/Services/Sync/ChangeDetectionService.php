<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\TeamBlockedException;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Models\SyncRun;
use App\Repositories\AccountRepository;
use App\Repositories\SyncRunRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * KTD11: ask the free analytics what changed, so paid requests go only to accounts that moved.
 * The comparison baseline is the snapshot each account's last successful sync committed.
 */
final class ChangeDetectionService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SyncRunRepository $runs,
        private readonly ShiftClock $clock,
        private readonly SyncPause $pause,
    ) {}

    /** @return list<SyncRequest> */
    public function detect(CarbonImmutable $now): array
    {
        $accounts = $this->accounts->syncable();
        if ($accounts->isEmpty() || $this->pause->isPaused()) {
            return [];
        }

        $range = $this->clock->window($now, config()->integer('fansapi.report_days'))
            ->analyticsRange(config()->integer('fansapi.analytics_span_days'));
        $ids = $accounts->map(fn (Account $account) => $account->external_id)->values()->all();
        $run = $this->runs->start(null, SyncKind::Detect);
        $this->runs->recordRequests($run, requests: 1);

        try {
            $team = $this->api->summary($ids, $range);
        } catch (TeamBlockedException $e) {
            $this->pause->pause();
            $this->runs->finish($run, RunOutcome::Failed, $e->getMessage());

            return [];
        } catch (FansApiException $e) {
            Log::warning('sync.detect.team_summary_failed', ['error' => $e->getMessage()]);
            $team = null;
        }

        $committed = $this->committedTotals($accounts, $range);
        if ($team !== null && $committed !== null && ! $team->salesDiffer($committed)) {
            $this->runs->finish($run, RunOutcome::Succeeded);

            return [];
        }

        $current = $this->api->summaries($ids, $range);
        $this->runs->recordRequests($run, requests: count($ids));
        $previous = $this->previousRangeSummaries($accounts, $range, $run);
        $this->runs->finish($run, RunOutcome::Succeeded);

        $requests = [];
        foreach ($accounts as $account) {
            $snapshot = $current[$account->external_id] ?? null;
            $kind = $this->decide($account, $snapshot, $previous[$account->external_id] ?? null);

            if ($kind !== null) {
                $requests[] = new SyncRequest($account->id, $kind, $snapshot);
            }
        }

        return $requests;
    }

    /**
     * @param  AnalyticsSummary|null  $previous  the account's summary now, over its stored snapshot's range,
     *                                           asked only when that range has moved
     */
    private function decide(Account $account, ?AnalyticsSummary $current, ?AnalyticsSummary $previous): ?SyncKind
    {
        $stored = $this->snapshotOf($account);

        if ($account->backfilled_at === null) {
            return SyncKind::Backfill;
        }

        // No answer from the analytics: sync normally and commit nothing.
        if ($current === null) {
            return SyncKind::Incremental;
        }

        // No baseline to compare refunds against: only a whole-window walk can vouch for the new one.
        if ($stored === null) {
            return SyncKind::Reconcile;
        }

        // The range moved overnight (the daily sweep). A refund since the last commit would be inside
        // the new snapshot but outside an incremental walk, so compare reversals over the old range first.
        if (! $stored->range->equals($current->range)) {
            return $previous !== null && $stored->reversalsDiffer($previous) ? SyncKind::Reconcile : SyncKind::Incremental;
        }

        if ($stored->reversalsDiffer($current)) {
            return SyncKind::Reconcile;
        }

        return $stored->salesDiffer($current) ? SyncKind::Incremental : null;
    }

    /**
     * Free. For accounts whose committed snapshot covers an older range, today's summary over that range.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<string, AnalyticsSummary>
     */
    private function previousRangeSummaries(Collection $accounts, DateRange $range, SyncRun $run): array
    {
        $byRange = [];
        foreach ($accounts as $account) {
            $stored = $this->snapshotOf($account);
            if ($stored !== null && ! $stored->range->equals($range)) {
                $byRange[$stored->range->from.'/'.$stored->range->to]['range'] = $stored->range;
                $byRange[$stored->range->from.'/'.$stored->range->to]['ids'][] = $account->external_id;
            }
        }

        $summaries = [];
        foreach ($byRange as $group) {
            $summaries += $this->api->summaries($group['ids'], $group['range']);
            $this->runs->recordRequests($run, requests: count($group['ids']));
        }

        return $summaries;
    }

    /** @param Collection<int, Account> $accounts */
    private function committedTotals(Collection $accounts, DateRange $range): ?AnalyticsSummary
    {
        $snapshots = [];

        foreach ($accounts as $account) {
            $snapshot = $this->snapshotOf($account);
            if ($snapshot === null || ! $snapshot->range->equals($range)) {
                return null;
            }
            $snapshots[] = $snapshot;
        }

        return AnalyticsSummary::sum($range, $snapshots);
    }

    private function snapshotOf(Account $account): ?AnalyticsSummary
    {
        return $account->analytics_snapshot === null ? null : AnalyticsSummary::fromArray($account->analytics_snapshot);
    }
}
