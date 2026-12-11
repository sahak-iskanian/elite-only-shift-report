<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use App\FansApi\Data\TypeTotals;
use App\FansApi\FansApi;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use Carbon\CarbonImmutable;

/** Proves the stored numbers against fansapi's own free analytics, per account and type. Spends no credits. */
final class SalesVerificationService
{
    public function __construct(
        private readonly FansApi $api,
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly ShiftClock $clock,
    ) {}

    public function verify(CarbonImmutable $now): VerificationResult
    {
        $range = $this->completeDays($now);
        $accounts = $this->accounts->syncable();
        $mismatches = [];

        foreach ($accounts as $account) {
            $reported = $this->api->totalsByType($account->external_id, $range);
            $stored = $this->sales->totalsByType($account, $range);

            foreach (array_unique([...array_keys($reported), ...array_keys($stored)]) as $type) {
                $ours = $stored[$type] ?? new TypeTotals(0, 0, 0);
                $theirs = $reported[$type] ?? new TypeTotals(0, 0, 0);

                if (! $ours->equals($theirs)) {
                    $mismatches[] = new Mismatch($account->display_name, (string) $type, $ours, $theirs);
                }
            }
        }

        return new VerificationResult($range, $accounts->count(), $mismatches);
    }

    /** Whole UTC days the stored data fully covers: from the day after the window opens through yesterday. */
    public function completeDays(CarbonImmutable $now): DateRange
    {
        $firstDate = $this->clock->window($now, config()->integer('fansapi.report_days'))->firstDate;

        return new DateRange(
            CarbonImmutable::parse($firstDate, 'UTC')->addDay()->format('Y-m-d'),
            $now->utc()->subDay()->format('Y-m-d'),
        );
    }
}
