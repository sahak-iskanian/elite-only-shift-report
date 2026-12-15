<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SyncKind;
use App\Services\Sync\SalesSyncService;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SyncSalesCommand extends Command
{
    protected $signature = 'sales:sync
        {--account= : Queue this account directly instead of running change detection}
        {--kind=incremental : With --account: backfill, incremental or reconcile}
        {--resume : Clear an out-of-credits pause first}';

    protected $description = 'Run one sync cycle: free change detection, then a queued sync for each account that changed';

    public function handle(SalesSyncService $sync): int
    {
        if ($this->option('resume')) {
            $sync->resume();
        }

        $account = $this->option('account');
        if (is_string($account) && $account !== '') {
            return $this->queueOne($sync, $account);
        }

        $queued = $sync->queueChangedAccounts(now());
        $this->info("{$queued} account(s) queued for sync.");

        return self::SUCCESS;
    }

    private function queueOne(SalesSyncService $sync, string $account): int
    {
        $kind = SyncKind::tryFrom((string) $this->option('kind'));
        if (! in_array($kind, [SyncKind::Backfill, SyncKind::Incremental, SyncKind::Reconcile], true)) {
            $this->error('--kind must be backfill, incremental or reconcile.');

            return self::FAILURE;
        }

        try {
            $sync->queueAccount($account, $kind);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued a {$kind->value} sync for {$account}.");

        return self::SUCCESS;
    }
}
