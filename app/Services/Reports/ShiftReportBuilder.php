<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Domain\Shift;
use App\Domain\ShiftTotal;
use App\Models\Account;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\Data\ModelRow;
use App\Services\Reports\Data\Totals;
use Illuminate\Support\Collection;

/** Pure assembly of query rows into the report: per model, per shift, per currency (R5–R7). */
final class ShiftReportBuilder
{
    private const DEFAULT_CURRENCY = 'USD';

    /**
     * @param  Collection<int, Account>  $accounts  in-scope accounts, in display order
     * @param  list<ShiftTotal>  $rows
     * @return list<CurrencyReport>
     */
    public function build(Collection $accounts, array $rows): array
    {
        $byCurrency = [];
        foreach ($rows as $row) {
            $byCurrency[$row->currency][] = $row;
        }

        if ($byCurrency === []) {
            $byCurrency[self::DEFAULT_CURRENCY] = [];
        }
        ksort($byCurrency);

        $reports = [];
        foreach ($byCurrency as $currency => $currencyRows) {
            $reports[] = $this->currencyReport((string) $currency, $accounts, $currencyRows);
        }

        return $reports;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  list<ShiftTotal>  $rows
     */
    private function currencyReport(string $currency, Collection $accounts, array $rows): CurrencyReport
    {
        $cells = [];
        $modelTotals = [];
        $shiftTotals = self::emptyShifts();
        $total = new Totals;

        $listed = $accounts->keyBy('id');

        foreach ($rows as $row) {
            // A row for an account that is not listed would make the model rows stop adding up to the totals.
            if (! $listed->has($row->accountId)) {
                continue;
            }

            $cells[$row->accountId] ??= self::emptyShifts();
            $modelTotals[$row->accountId] ??= new Totals;

            $buckets = [$cells[$row->accountId][$row->shift->value], $modelTotals[$row->accountId], $shiftTotals[$row->shift->value], $total];
            foreach ($buckets as $bucket) {
                $bucket->add($row->category, $row->grossCents, $row->netCents, $row->sales);
            }
        }

        $models = $accounts->map(fn (Account $account) => new ModelRow(
            accountId: $account->id,
            name: $account->display_name,
            shifts: $cells[$account->id] ?? self::emptyShifts(),
            total: $modelTotals[$account->id] ?? new Totals,
            hasSyncError: $account->last_error !== null,
        ))->values()->all();

        return new CurrencyReport($currency, $models, $shiftTotals, $total, self::mostProfitable($shiftTotals));
    }

    /**
     * @param  array<int, Totals>  $shiftTotals
     * @return list<Shift>
     */
    private static function mostProfitable(array $shiftTotals): array
    {
        $winners = [];
        $best = null;

        foreach ($shiftTotals as $shift => $totals) {
            if ($totals->sales() === 0) {
                continue;
            }

            $comparison = $best === null ? 1 : $totals->compareTo($best);
            if ($comparison > 0) {
                [$winners, $best] = [[Shift::from($shift)], $totals];
            } elseif ($comparison === 0) {
                $winners[] = Shift::from($shift);
            }
        }

        return $winners;
    }

    /** @return array<int, Totals> */
    private static function emptyShifts(): array
    {
        $shifts = [];
        foreach (Shift::cases() as $shift) {
            $shifts[$shift->value] = new Totals;
        }

        return $shifts;
    }
}
