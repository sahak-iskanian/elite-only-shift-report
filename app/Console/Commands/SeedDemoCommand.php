<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Shift;
use App\Services\Demo\DemoDataService;
use Illuminate\Console\Command;
use RuntimeException;

final class SeedDemoCommand extends Command
{
    protected $signature = 'demo:seed';

    protected $description = 'Fill an empty database with made-up models and sales, to try the report without a fansapi key';

    public function handle(DemoDataService $demo): int
    {
        try {
            $totals = $demo->seed(now());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $dollars = fn (int $cents): string => '$'.number_format($cents / 100, 2);

        $this->info('Demo data added: 12 made-up models, 30 days of sales. Open http://localhost.');
        $this->line('With All sales selected, the shift cards (Net or Gross) should match these totals, worked out without the report query:');
        $this->table(
            ['Shift', 'Net', 'Gross', 'Sales'],
            array_map(fn (Shift $shift): array => [
                "Shift {$shift->value} ({$shift->hours()})",
                $dollars($totals[$shift->value]['net']),
                $dollars($totals[$shift->value]['gross']),
                (string) $totals[$shift->value]['sales'],
            ], Shift::cases()),
        );

        return self::SUCCESS;
    }
}
