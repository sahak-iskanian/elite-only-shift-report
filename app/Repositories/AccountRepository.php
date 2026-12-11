<?php

declare(strict_types=1);

namespace App\Repositories;

use App\FansApi\Data\AccountData;
use App\FansApi\Data\AnalyticsSummary;
use App\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountRepository
{
    public function find(int $id): ?Account
    {
        return Account::query()->find($id);
    }

    public function findByExternalId(string $externalId): ?Account
    {
        return Account::query()->where('external_id', $externalId)->first();
    }

    public function any(): bool
    {
        return Account::query()->exists();
    }

    /**
     * Accounts the sync may call: in scope and authenticated.
     *
     * @return Collection<int, Account>
     */
    public function syncable(): Collection
    {
        return Account::query()->where('in_scope', true)->where('is_authenticated', true)->orderBy('id')->get();
    }

    /**
     * Accounts the report shows, quiet or not (R6).
     *
     * @return Collection<int, Account>
     */
    public function inScope(): Collection
    {
        return Account::query()->where('in_scope', true)->orderBy('display_name')->orderBy('id')->get();
    }

    /**
     * Mirror the API's account list. Accounts the API no longer returns leave the scope but keep their sales.
     *
     * @param  list<AccountData>  $remote
     * @param  list<string>  $allowlist  empty means every account
     */
    public function syncDirectory(array $remote, array $allowlist): void
    {
        $rows = array_map(fn (AccountData $account) => [
            'external_id' => $account->externalId,
            'display_name' => $account->displayName,
            'is_authenticated' => $account->isAuthenticated,
            'in_scope' => $allowlist === [] || in_array($account->externalId, $allowlist, true),
        ], $remote);

        DB::transaction(function () use ($rows): void {
            Account::query()->upsert($rows, ['external_id'], ['display_name', 'is_authenticated', 'in_scope']);
            Account::query()->whereNotIn('external_id', array_column($rows, 'external_id'))->update(['in_scope' => false]);
        });
    }

    public function saveWalkProgress(Account $account, CarbonImmutable $from, ?int $marker, ?CarbonImmutable $newestOnPage): void
    {
        $account->update([
            'walk_from' => $from,
            'walk_marker' => $marker,
            'walk_newest_at' => self::later($account->walk_newest_at, $newestOnPage),
        ]);
    }

    /** Close a fully walked window (KTD3). The snapshot is kept when none is given. */
    public function completeWalk(Account $account, CarbonImmutable $now, ?AnalyticsSummary $snapshot): void
    {
        $account->update([
            'watermark' => self::later($account->watermark, $account->walk_newest_at),
            'walk_from' => null,
            'walk_marker' => null,
            'walk_newest_at' => null,
            'backfilled_at' => $account->backfilled_at ?? $now,
            'last_synced_at' => $now,
            'last_error' => null,
            'analytics_snapshot' => $snapshot?->toArray() ?? $account->analytics_snapshot,
        ]);
    }

    public function recordError(Account $account, string $error): void
    {
        $account->update(['last_error' => Str::limit($error, 480)]);
    }

    public function markUnauthenticated(Account $account, string $error): void
    {
        $account->update(['is_authenticated' => false, 'last_error' => Str::limit($error, 480)]);
    }

    private static function later(?CarbonImmutable $a, ?CarbonImmutable $b): ?CarbonImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return $a->max($b);
    }
}
