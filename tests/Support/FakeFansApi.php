<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\DateRange;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Data\TransactionData;
use App\FansApi\Data\TransactionPage;
use App\FansApi\Data\TypeTotals;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\FansApi;
use Carbon\CarbonImmutable;

/**
 * In-memory fansapi. It pages like the live API (newest first, bounded by the start date,
 * inclusive timestamp cursor) and computes its analytics from the same sales, reversals included.
 */
final class FakeFansApi implements FansApi
{
    public int $pageSize = 2;

    public int $transactionRequests = 0;

    public int $analyticsRequests = 0;

    public ?FansApiException $analyticsFailure = null;

    /** @var list<AccountData> */
    private array $accounts = [];

    /** @var array<string, array<string, TransactionData>> */
    private array $sales = [];

    /** @var array<string, array{failure: FansApiException, after: int}> */
    private array $failures = [];

    public function addAccount(string $externalId, string $name = 'Model', bool $authenticated = true): self
    {
        $this->accounts[] = new AccountData($externalId, $name, $authenticated);

        return $this;
    }

    public function addSale(
        string $accountId,
        string $id,
        string $soldAtUtc,
        int $grossCents = 1000,
        string $type = 'message',
        string $status = 'done',
        string $currency = 'USD',
    ): self {
        $net = intdiv($grossCents * 4, 5);
        $this->sales[$accountId][$id] = new TransactionData(
            $id, $grossCents, $net, $grossCents - $net, 0, 0, $currency, $type, $status, CarbonImmutable::parse($soldAtUtc, 'UTC'),
        );

        return $this;
    }

    public function setStatus(string $accountId, string $id, string $status): self
    {
        $sale = $this->sales[$accountId][$id];
        $this->sales[$accountId][$id] = new TransactionData(
            $sale->externalId, $sale->grossCents, $sale->netCents, $sale->feeCents, $sale->vatCents,
            $sale->taxCents, $sale->currency, $sale->type, $status, $sale->soldAt,
        );

        return $this;
    }

    /** The account's next transaction call fails, after $afterPages calls succeed. */
    public function failNextTransactions(string $accountId, FansApiException $failure, int $afterPages = 0): self
    {
        $this->failures[$accountId] = ['failure' => $failure, 'after' => $afterPages];

        return $this;
    }

    public function accounts(): array
    {
        return $this->accounts;
    }

    public function transactions(string $accountId, CarbonImmutable $from, ?int $marker): TransactionPage
    {
        $this->transactionRequests++;
        $this->throwQueuedFailure($accountId);

        $rows = array_values(array_filter(
            $this->sales[$accountId] ?? [],
            fn (TransactionData $sale) => $sale->soldAt->gte($from)
                && ($marker === null || $sale->soldAt->getTimestamp() <= $marker),
        ));
        usort($rows, fn (TransactionData $a, TransactionData $b) => $b->soldAt <=> $a->soldAt);

        $next = $rows[$this->pageSize] ?? null;

        return new TransactionPage(array_slice($rows, 0, $this->pageSize), $next !== null, $next?->soldAt->getTimestamp(), 1);
    }

    public function summary(array $accountIds, DateRange $range): AnalyticsSummary
    {
        $this->analyticsRequests++;

        if ($this->analyticsFailure !== null) {
            throw $this->analyticsFailure;
        }

        return AnalyticsSummary::sum($range, array_map(fn (string $id) => $this->summaryFor($id, $range), $accountIds));
    }

    public function summaries(array $accountIds, DateRange $range): array
    {
        $this->analyticsRequests += count($accountIds);

        if ($this->analyticsFailure !== null) {
            return [];
        }

        $summaries = [];
        foreach ($accountIds as $id) {
            $summaries[$id] = $this->summaryFor($id, $range);
        }

        return $summaries;
    }

    public function totalsByType(string $accountId, DateRange $range): array
    {
        $this->analyticsRequests++;

        $totals = [];
        foreach ($this->inRange($accountId, $range) as $sale) {
            $current = $totals[$sale->type] ?? new TypeTotals(0, 0, 0);
            $totals[$sale->type] = new TypeTotals($current->sales + 1, $current->grossCents + $sale->grossCents, $current->netCents + $sale->netCents);
        }

        return $totals;
    }

    private function throwQueuedFailure(string $accountId): void
    {
        if (! isset($this->failures[$accountId])) {
            return;
        }

        if ($this->failures[$accountId]['after'] > 0) {
            $this->failures[$accountId]['after']--;

            return;
        }

        $failure = $this->failures[$accountId]['failure'];
        unset($this->failures[$accountId]);

        throw $failure;
    }

    private function summaryFor(string $accountId, DateRange $range): AnalyticsSummary
    {
        $sales = $this->inRange($accountId, $range);
        $count = fn (string $status) => count(array_filter($sales, fn (TransactionData $sale) => $sale->status === $status));

        return new AnalyticsSummary(
            $range,
            succeeded: $count('done'),
            refunded: $count('undo'),
            disputed: 0,
            grossCents: array_sum(array_map(fn (TransactionData $sale) => $sale->grossCents, $sales)),
            netCents: array_sum(array_map(fn (TransactionData $sale) => $sale->netCents, $sales)),
        );
    }

    /** @return list<TransactionData> */
    private function inRange(string $accountId, DateRange $range): array
    {
        return array_values(array_filter(
            $this->sales[$accountId] ?? [],
            fn (TransactionData $sale) => $sale->soldAt->gte($range->startsAt()) && $sale->soldAt->lt($range->endsBefore()),
        ));
    }
}
