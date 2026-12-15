<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunOutcome;
use App\Enums\SyncKind;
use App\Models\Account;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class SyncRunRepository
{
    public function start(?Account $account, SyncKind $kind): SyncRun
    {
        return SyncRun::query()->create([
            'account_id' => $account?->id,
            'kind' => $kind,
            'outcome' => RunOutcome::Running,
            'requests' => 0,
            'credits_used' => 0,
            'rows_upserted' => 0,
            'started_at' => now(),
        ]);
    }

    public function recordRequests(SyncRun $run, int $requests, int $credits = 0, int $rows = 0): void
    {
        $run->update([
            'requests' => $run->requests + $requests,
            'credits_used' => $run->credits_used + $credits,
            'rows_upserted' => $run->rows_upserted + $rows,
        ]);
    }

    public function finish(SyncRun $run, RunOutcome $outcome, ?string $error = null): SyncRun
    {
        $run->update([
            'outcome' => $outcome,
            'error' => $error === null ? null : Str::limit($error, 480),
            'finished_at' => now(),
        ]);

        return $run;
    }

    public function lastSuccessAt(SyncKind $kind): ?CarbonImmutable
    {
        $finishedAt = SyncRun::query()
            ->where('kind', $kind)
            ->where('outcome', RunOutcome::Succeeded)
            ->max('finished_at');

        return $finishedAt === null ? null : CarbonImmutable::parse((string) $finishedAt)->utc();
    }

    /** When this account last finished a run of this kind successfully. */
    public function lastSuccessFor(Account $account, SyncKind $kind): ?CarbonImmutable
    {
        $finishedAt = SyncRun::query()
            ->where('account_id', $account->id)
            ->where('kind', $kind)
            ->where('outcome', RunOutcome::Succeeded)
            ->max('finished_at');

        return $finishedAt === null ? null : CarbonImmutable::parse((string) $finishedAt)->utc();
    }

    /** The last successful run of this kind that started before the given time. */
    public function lastSuccessBefore(SyncKind $kind, CarbonImmutable $before): ?CarbonImmutable
    {
        $finishedAt = SyncRun::query()
            ->where('kind', $kind)
            ->where('outcome', RunOutcome::Succeeded)
            ->where('started_at', '<', $before)
            ->max('finished_at');

        return $finishedAt === null ? null : CarbonImmutable::parse((string) $finishedAt)->utc();
    }

    /** @return array{requests: int, credits: int} */
    public function usageSince(CarbonImmutable $since): array
    {
        $totals = SyncRun::query()
            ->where('started_at', '>=', $since)
            ->selectRaw('coalesce(sum(requests), 0) as requests, coalesce(sum(credits_used), 0) as credits')
            ->toBase()
            ->first();

        return ['requests' => (int) ($totals->requests ?? 0), 'credits' => (int) ($totals->credits ?? 0)];
    }
}
