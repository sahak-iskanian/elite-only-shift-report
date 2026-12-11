<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\SaleCategory;
use App\Domain\Shift;
use Carbon\CarbonImmutable;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $account_id
 * @property string $external_id
 * @property int $gross_cents
 * @property int $net_cents
 * @property int $fee_cents
 * @property int $vat_cents
 * @property int $tax_cents
 * @property string $currency
 * @property string $type
 * @property SaleCategory $category
 * @property string $status
 * @property CarbonImmutable $sold_at
 * @property CarbonImmutable $shift_date
 * @property Shift $shift
 */
final class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    /** Refunds and chargebacks both arrive as this status (A6). Excluded from every total (R15). */
    public const STATUS_REVERSED = 'undo';

    /** @var list<string> */
    public const KNOWN_STATUSES = ['loading', 'done', 'undo'];

    protected $fillable = [
        'account_id', 'external_id', 'gross_cents', 'net_cents', 'fee_cents', 'vat_cents', 'tax_cents',
        'currency', 'type', 'category', 'status', 'sold_at', 'shift_date', 'shift',
    ];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    protected function casts(): array
    {
        return [
            'gross_cents' => 'integer',
            'net_cents' => 'integer',
            'fee_cents' => 'integer',
            'vat_cents' => 'integer',
            'tax_cents' => 'integer',
            'category' => SaleCategory::class,
            'sold_at' => 'immutable_datetime',
            'shift_date' => 'immutable_date',
            'shift' => Shift::class,
        ];
    }
}
