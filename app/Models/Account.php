<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $external_id
 * @property string $display_name
 * @property bool $is_authenticated
 * @property bool $in_scope
 * @property CarbonImmutable|null $watermark
 * @property CarbonImmutable|null $walk_from
 * @property int|null $walk_marker
 * @property CarbonImmutable|null $walk_newest_at
 * @property CarbonImmutable|null $backfilled_at
 * @property CarbonImmutable|null $last_synced_at
 * @property string|null $last_error
 * @property array<string, mixed>|null $analytics_snapshot
 */
final class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $fillable = [
        'external_id', 'display_name', 'is_authenticated', 'in_scope',
        'watermark', 'walk_from', 'walk_marker', 'walk_newest_at',
        'backfilled_at', 'last_synced_at', 'last_error', 'analytics_snapshot', 'sync_requested_at',
    ];

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    protected function casts(): array
    {
        return [
            'is_authenticated' => 'boolean',
            'in_scope' => 'boolean',
            'watermark' => 'immutable_datetime',
            'walk_from' => 'immutable_datetime',
            'walk_marker' => 'integer',
            'walk_newest_at' => 'immutable_datetime',
            'backfilled_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'analytics_snapshot' => 'array',
            'sync_requested_at' => 'immutable_datetime',
        ];
    }
}
