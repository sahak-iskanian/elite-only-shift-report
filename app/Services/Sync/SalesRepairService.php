<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\DateRange;
use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\FansApi;
use App\Models\Account;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Repositories\SyncRunRepository;
use App\Services\Verification\SalesVerificationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * Finds and repairs drift between the stored sales and fansapi's own figures (free analytics).
 *
 * Change detection pays only for what changed, so a sale that shows up in the API long after its
 * timestamp, or a refund missed while a sync failed, can slip past it. Once an hour this compares,
 * per account and over the complete UTC days the stored data covers, the gross, the net and the
 * number of refunded sales with fansapi's summary. An account that differs gets one full re-read
 * for those fansapi figures. If it still differs after that re-read, it is flagged on the report and
 * not re-read again until fansapi's figures change, so a difference no re-read can fix cannot keep
 * spending credits. A re-read that failed is tried again after six hours.
 */
final class SalesRepairService
{
    private const RETRY_FAILED_AFTER_HOURS = 6;

    private const KEEP_DAYS = 3;

    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly SyncRunRepository $runs,
        private readonly SalesSyncService $sync,
        private readonly SalesVerificationService $verifier,
        private readonly SyncPause $pause,
        private readonly Cache $cache,
    ) {}

    public function repair(CarbonImmutable $now): RepairResult
    {
        $range = $this->verifier->completeDays($now);
        $accounts = $this->accounts->syncable();

        if ($this->pause->isPaused() || $accounts->isEmpty() || $range->from > $range->to) {
            return new RepairResult($range, 0, [], [], []);
        }

        $run = $this->runs->start(null, SyncKind::Verify);

        try {
            $ids = $accounts->map(fn (Account $account): string => $account->external_id)->values()->all();
            $theirs = $this->api->summaries($ids, $range); // free; an account with no answer is checked next time
            $this->runs->recordRequests($run, requests: count($ids));

            if ($theirs === []) {
                $this->runs->finish($run, RunOutcome::Failed, 'fansapi answered none of the summary requests');

                return new RepairResult($range, 0, [], [], [], failure: 'fansapi answered none of the summary requests; nothing was checked.');
            }

            $ours = $this->sales->totalsPerAccount($range);
            [$queued, $flagged, $waiting] = [[], [], []];

            foreach ($accounts as $account) {
                $summary = $theirs[$account->external_id] ?? null;
                if ($summary === null) {
                    continue;
                }

                $figures = self::figures($summary, $range);
                if (self::matches($figures, $ours[$account->id] ?? null)) {
                    $this->cache->forget(self::key($account));

                    continue;
                }

                match ($this->decide($account, $figures, $now)) {
                    'wait' => $waiting[] = $account->display_name,
                    'flag' => $flagged[] = $this->flag($account, $range),
                    'reread' => $queued[] = $this->reread($account, $figures, $now),
                };
            }

            $this->runs->finish($run, RunOutcome::Succeeded);

            return new RepairResult($range, count($theirs), $queued, $flagged, $waiting);
        } catch (Throwable $e) {
            $this->runs->finish($run, RunOutcome::Failed, $e->getMessage());

            throw $e;
        }
    }

    /**
     * What to do about an account that differs.
     *
     * @param  array{gross: int, net: int, refunded: int, from: string, to: string}  $figures
     */
    private function decide(Account $account, array $figures, CarbonImmutable $now): string
    {
        if ($account->sync_requested_at !== null) {
            return 'wait'; // a sync is already queued; check again next hour
        }

        /** @var array{figures: array<string, int|string>, at: string}|null $tried */
        $tried = $this->cache->get(self::key($account));
        if ($tried === null || $tried['figures'] !== $figures) {
            return 'reread'; // a new difference, or fansapi's figures changed since the last re-read
        }

        $triedAt = CarbonImmutable::parse($tried['at']);
        $reread = $this->runs->lastSuccessFor($account, SyncKind::Reconcile);
        if ($reread !== null && $reread->gte($triedAt)) {
            return 'flag'; // re-read finished and the same difference is still there
        }

        return $triedAt->lt($now->subHours(self::RETRY_FAILED_AFTER_HOURS)) ? 'reread' : 'wait';
    }

    /** @param  array{gross: int, net: int, refunded: int, from: string, to: string}  $figures */
    private function reread(Account $account, array $figures, CarbonImmutable $now): string
    {
        $this->cache->put(self::key($account), ['figures' => $figures, 'at' => $now->toIso8601String()], $now->addDays(self::KEEP_DAYS));
        $this->sync->queueAccount($account->external_id, SyncKind::Reconcile);

        return $account->display_name;
    }

    private function flag(Account $account, DateRange $range): string
    {
        $this->accounts->recordError($account, "Stored totals for {$range->from} to {$range->to} still differ from fansapi after a full re-read.");

        return $account->display_name;
    }

    /** @return array{gross: int, net: int, refunded: int, from: string, to: string} */
    private static function figures(AnalyticsSummary $summary, DateRange $range): array
    {
        return ['gross' => $summary->grossCents, 'net' => $summary->netCents, 'refunded' => $summary->refunded, 'from' => $range->from, 'to' => $range->to];
    }

    /**
     * fansapi's summary counts every sale of the days, refunded ones included, and their number apart.
     *
     * @param  array{gross: int, net: int, refunded: int, from: string, to: string}  $figures
     * @param  array{gross: int, net: int, refunded: int}|null  $stored
     */
    private static function matches(array $figures, ?array $stored): bool
    {
        $stored ??= ['gross' => 0, 'net' => 0, 'refunded' => 0];

        return $stored['gross'] === $figures['gross']
            && $stored['net'] === $figures['net']
            && $stored['refunded'] === $figures['refunded'];
    }

    private static function key(Account $account): string
    {
        return "repair:{$account->id}";
    }
}
