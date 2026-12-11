<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $account_id
 * @property SyncKind $kind
 * @property RunOutcome $outcome
 * @property int $requests
 * @property int $credits_used
 * @property int $rows_upserted
 * @property string|null $error
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 */
final class SyncRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'account_id', 'kind', 'outcome', 'requests', 'credits_used', 'rows_upserted', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => SyncKind::class,
            'outcome' => RunOutcome::class,
            'requests' => 'integer',
            'credits_used' => 'integer',
            'rows_upserted' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
