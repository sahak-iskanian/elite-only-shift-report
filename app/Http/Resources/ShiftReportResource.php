<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Shift;
use App\Services\Reports\Data\CurrencyReport;
use App\Services\Reports\Data\ModelRow;
use App\Services\Reports\Data\ShiftReport;
use App\Services\Reports\Data\Totals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Attributes\PreserveKeys;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape of the report. Amounts are integer cents; the page formats them.
 * Keys are preserved so per-shift maps stay keyed "1", "2", "3" instead of being re-indexed from 0.
 */
#[PreserveKeys]
final class ShiftReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ShiftReport $report */
        $report = $this->resource;

        return [
            'window' => [
                'first_date' => $report->window->firstDate,
                'last_date' => $report->window->lastDate,
                'starts_at' => $report->window->startsAt->toIso8601String(),
                'timezone' => $report->timezone,
            ],
            'shifts' => array_map(fn (Shift $shift) => ['id' => $shift->value, 'hours' => $shift->hours()], Shift::cases()),
            'currencies' => array_map(fn (CurrencyReport $currency) => [
                'currency' => $currency->currency,
                'most_profitable' => array_map(fn (Shift $shift) => $shift->value, $currency->mostProfitable),
                'total' => self::totals($currency->total),
                'shift_totals' => self::byShift($currency->shiftTotals),
                'models' => array_map(fn (ModelRow $model) => [
                    'account_id' => $model->accountId,
                    'name' => $model->name,
                    'has_sync_error' => $model->hasSyncError,
                    'total' => self::totals($model->total),
                    'shifts' => self::byShift($model->shifts),
                ], $currency->models),
            ], $report->currencies),
            'sync' => [
                'last_synced_at' => $report->sync->lastSyncedAt?->toIso8601String(),
                'is_stale' => $report->sync->isStale,
                'sync_enabled' => $report->sync->syncEnabled,
                'paused_until' => $report->sync->pausedUntil?->toIso8601String(),
                'failing_accounts' => $report->sync->failingAccounts,
                'requests_24h' => $report->sync->requests24h,
                'credits_24h' => $report->sync->credits24h,
                'waiting_accounts' => $report->sync->waitingAccounts,
                'waiting_since' => $report->sync->waitingSince?->toIso8601String(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function totals(Totals $totals): array
    {
        return [
            'gross' => $totals->gross(),
            'net' => $totals->net(),
            'sales' => $totals->sales(),
            'categories' => $totals->categories(),
        ];
    }

    /**
     * @param  array<int, Totals>  $shifts  keyed by shift number
     * @return array<int, array<string, mixed>> keyed by shift number, so it encodes as {"1": …, "2": …, "3": …}
     */
    private static function byShift(array $shifts): array
    {
        return array_map(self::totals(...), $shifts);
    }
}
