<?php

declare(strict_types=1);

namespace App\FansApi;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\FansApiException;
use Carbon\CarbonImmutable;

/** The only door to fansapi.com. Every failure surfaces as a FansApiException subtype (KTD7). */
interface FansApi
{
    /**
     * @return list<AccountData>
     *
     * @throws FansApiException
     */
    public function accounts(): array;

    /**
     * One paid page of an account's transactions, newest first, no older than $from, starting at $marker.
     *
     * @throws FansApiException
     */
    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage;

    /**
     * Free. One summary for all the given accounts together.
     *
     * @param  list<string>  $accountIds
     *
     * @throws FansApiException
     */
    public function summary(array $accountIds, DateRange $range): AnalyticsSummary;

    /**
     * Free. One summary per account, asked in parallel. Accounts whose call failed are left out.
     *
     * @param  list<string>  $accountIds
     * @return array<string, AnalyticsSummary>
     */
    public function summaries(array $accountIds, DateRange $range): array;

    /**
     * Free. Count and totals per transaction type, reversed sales included.
     *
     * @return array<string, TypeTotals>
     *
     * @throws FansApiException
     */
    public function totalsByType(string $accountId, DateRange $range): array;
}
