<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Sync\SalesRepairService;
use Illuminate\Console\Command;

final class RepairSalesCommand extends Command
{
    protected $signature = 'sales:repair';

    protected $description = 'Compare stored totals per account with the free fansapi analytics and re-read every account that differs';

    public function handle(SalesRepairService $repair): int
    {
        $result = $repair->repair(now());
        $period = "{$result->range->from} to {$result->range->to}";

        if ($result->failure !== null) {
            $this->error($result->failure);

            return self::FAILURE;
        }

        $this->info("Checked {$result->accountsChecked} account(s) against fansapi for {$period}.");
        $this->line(sprintf(
            '%d re-read, %d flagged as still different, %d left for later (a sync or re-read is under way).',
            count($result->queued),
            count($result->flagged),
            count($result->waiting),
        ));

        foreach ($result->queued as $name) {
            $this->line("  re-read: {$name}");
        }
        foreach ($result->flagged as $name) {
            $this->warn("  flagged: {$name}");
        }

        return self::SUCCESS;
    }
}
