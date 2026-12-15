<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\DateRange;
use App\Domain\ReportWindow;
use App\Domain\SaleCategory;
use App\Domain\Shift;
use App\Domain\ShiftTotal;
use App\FansApi\Data\TypeTotals;
use App\Models\Account;
use App\Models\Sale;

final class SaleRepository
{
    private const UPDATABLE = [
        'gross_cents', 'net_cents', 'fee_cents', 'vat_cents', 'tax_cents',
        'currency', 'type', 'category', 'status', 'sold_at', 'shift_date', 'shift',
    ];

    /**
     * Insert new sales and update changed ones in one statement (KTD2).
     *
     * @param  list<array<string, int|string>>  $rows
     * @return int rows written
     */
    public function upsert(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        // PostgreSQL refuses to touch one row twice in one statement, so keep the last copy of each sale.
        $unique = [];
        foreach ($rows as $row) {
            $unique[$row['account_id'].':'.$row['external_id']] = $row;
        }

        Sale::query()->upsert(array_values($unique), ['account_id', 'external_id'], self::UPDATABLE);

        return count($unique);
    }

    /**
     * The whole report in one grouped query over the stored shift columns (KTD5).
     *
     * @return list<ShiftTotal> reversed sales left out (R15), in-scope accounts only
     */
    public function shiftTotals(ReportWindow $window): array
    {
        return Sale::query()
            ->join('accounts', 'accounts.id', '=', 'sales.account_id')
            ->where('accounts.in_scope', true)
            ->whereBetween('sales.shift_date', [$window->firstDate, $window->lastDate])
            ->where('sales.status', '!=', Sale::STATUS_REVERSED)
            ->groupBy('sales.account_id', 'sales.shift', 'sales.category', 'sales.currency')
            ->orderBy('sales.account_id')
            ->orderBy('sales.shift')
            ->orderBy('sales.category')
            ->orderBy('sales.currency')
            ->selectRaw('sales.account_id, sales.shift, sales.category, sales.currency')
            ->selectRaw('sum(sales.gross_cents) as gross, sum(sales.net_cents) as net, count(*) as sales')
            ->toBase()
            ->get()
            ->map(fn (object $row) => new ShiftTotal(
                accountId: (int) $row->account_id,
                shift: Shift::from((int) $row->shift),
                category: SaleCategory::from((string) $row->category),
                currency: (string) $row->currency,
                grossCents: (int) $row->gross,
                netCents: (int) $row->net,
                sales: (int) $row->sales,
            ))
            ->values()
            ->all();
    }

    /**
     * Per account over whole UTC days: gross, net and refunded count, refunded sales included in the
     * totals, which is how fansapi's free summary counts them.
     *
     * @return array<int, array{gross: int, net: int, refunded: int}>
     */
    public function totalsPerAccount(DateRange $range): array
    {
        return Sale::query()
            ->where('sold_at', '>=', $range->startsAt())
            ->where('sold_at', '<', $range->endsBefore())
            ->groupBy('account_id')
            ->selectRaw('account_id, sum(gross_cents) as gross, sum(net_cents) as net, count(*) filter (where status = ?) as refunded', [Sale::STATUS_REVERSED])
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->account_id => ['gross' => (int) $row->gross, 'net' => (int) $row->net, 'refunded' => (int) $row->refunded]])
            ->all();
    }

    /** @return array<string, TypeTotals> per raw type, reversed sales included, to match the fansapi analytics (A12) */
    public function totalsByType(Account $account, DateRange $range): array
    {
        return Sale::query()
            ->where('account_id', $account->id)
            ->where('sold_at', '>=', $range->startsAt())
            ->where('sold_at', '<', $range->endsBefore())
            ->groupBy('type')
            ->selectRaw('type, count(*) as sales, sum(gross_cents) as gross, sum(net_cents) as net')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(string) $row->type => new TypeTotals((int) $row->sales, (int) $row->gross, (int) $row->net)])
            ->all();
    }
}
