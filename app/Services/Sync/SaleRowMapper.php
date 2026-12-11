<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Domain\SaleCategory;
use App\Domain\ShiftClock;
use App\FansApi\Data\TransactionData;
use App\Models\Account;
use App\Models\Sale;
use Illuminate\Support\Facades\Log;

/** Turns API transactions into rows for the sales table, assigning shift and category once (KTD5). */
final class SaleRowMapper
{
    /** @var array<string, true> */
    private array $reportedStatuses = [];

    public function __construct(private readonly ShiftClock $clock) {}

    /**
     * @param  list<TransactionData>  $transactions
     * @return list<array<string, int|string>>
     */
    public function rows(Account $account, array $transactions): array
    {
        return array_map(function (TransactionData $sale) use ($account): array {
            $this->reportUnknownStatus($sale->status);
            $slot = $this->clock->slotFor($sale->soldAt);

            return [
                'account_id' => $account->id,
                'external_id' => $sale->externalId,
                'gross_cents' => $sale->grossCents,
                'net_cents' => $sale->netCents,
                'fee_cents' => $sale->feeCents,
                'vat_cents' => $sale->vatCents,
                'tax_cents' => $sale->taxCents,
                'currency' => $sale->currency,
                'type' => $sale->type,
                'category' => SaleCategory::fromApiType($sale->type)->value,
                'status' => $sale->status,
                'sold_at' => $sale->soldAt->utc()->format('Y-m-d H:i:sP'),
                'shift_date' => $slot->date,
                'shift' => $slot->shift->value,
            ];
        }, $transactions);
    }

    /** An unknown status still counts as a sale (R15); log it once so it can be reviewed. */
    private function reportUnknownStatus(string $status): void
    {
        if (in_array($status, Sale::KNOWN_STATUSES, true) || isset($this->reportedStatuses[$status])) {
            return;
        }

        $this->reportedStatuses[$status] = true;
        Log::warning('fansapi.unknown_status', ['status' => $status]);
    }
}
