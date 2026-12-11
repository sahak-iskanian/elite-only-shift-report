<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\FansApi\Data\TypeTotals;
use App\Services\Verification\Mismatch;
use App\Services\Verification\SalesVerificationService;
use Illuminate\Console\Command;

final class VerifySalesCommand extends Command
{
    protected $signature = 'sales:verify';

    protected $description = 'Compare stored sales per account and type with the free fansapi analytics (no credits)';

    public function handle(SalesVerificationService $verifier): int
    {
        $result = $verifier->verify(now());
        $period = "{$result->range->from} to {$result->range->to}";

        if ($result->mismatches === []) {
            $this->info("All {$result->accountsChecked} account(s) match the fansapi analytics for {$period}.");

            return self::SUCCESS;
        }

        $this->error(count($result->mismatches)." difference(s) for {$period}:");
        $this->table(
            ['Account', 'Type', 'Stored (sales / gross)', 'fansapi (sales / gross)'],
            array_map(fn (Mismatch $m) => [$m->account, $m->type, self::describe($m->stored), self::describe($m->reported)], $result->mismatches),
        );

        return self::FAILURE;
    }

    private static function describe(TypeTotals $totals): string
    {
        return sprintf('%d / %s', $totals->sales, number_format($totals->grossCents / 100, 2, '.', ''));
    }
}
