<?php

declare(strict_types=1);

namespace App\Repositories;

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
}
