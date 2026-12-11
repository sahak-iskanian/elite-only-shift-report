<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SyncKind;
use App\FansApi\Data\AnalyticsSummary;
use App\FansApi\Exceptions\FansApiException;
use App\FansApi\Exceptions\RateLimitedException;
use App\FansApi\Exceptions\TransientApiException;
use App\Services\Sync\AccountSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queue wrapper around AccountSyncService. It only decides what the queue does with each failure:
 * wait out a rate limit, retry a transient error up to three times, give up on anything else.
 */
final class SyncAccountSalesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Unlimited attempts, because rate-limit releases count as attempts; maxExceptions bounds real failures. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 300;

    /** Safety expiry for the unique lock if a worker dies mid-job. */
    public int $uniqueFor = 3600;

    public function __construct(
        public int $accountId,
        public SyncKind $kind,
        public ?AnalyticsSummary $snapshot = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_map('intval', (array) config('fansapi.retry_backoff_seconds'));
    }

    public function retryUntil(): CarbonImmutable
    {
        return now()->addHours(2);
    }

    public function handle(AccountSyncService $sync): void
    {
        try {
            $sync->sync($this->accountId, $this->kind, $this->snapshot);
        } catch (RateLimitedException $e) {
            $this->release($e->retryAfterSeconds);
        } catch (TransientApiException $e) {
            throw $e;
        } catch (FansApiException $e) {
            $this->fail($e);
        }
    }
}
