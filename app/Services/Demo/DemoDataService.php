<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Domain\Shift;
use App\Domain\ShiftClock;
use App\FansApi\Data\AccountData;
use App\FansApi\Data\TransactionData;
use App\Models\Sale;
use App\Repositories\AccountRepository;
use App\Repositories\SaleRepository;
use App\Services\Reports\ReportCache;
use App\Services\Sync\SaleRowMapper;
use Carbon\CarbonImmutable;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Made-up models and sales for trying the report without a fansapi key. The sales go through the
 * same mapper as synced ones, so shift, shift date and category are assigned exactly as for real data.
 */
final class DemoDataService
{
    private const MODELS = 12;

    /** API transaction type => share in percent, and its price range in cents. */
    private const TYPES = [
        'message' => [80, 300, 6000],
        'tip' => [15, 500, 10000],
        'new_subscription' => [3, 999, 1999],
        'recurring_subscription' => [2, 999, 1999],
    ];

    private Randomizer $random;

    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly SaleRepository $sales,
        private readonly SaleRowMapper $mapper,
        private readonly ShiftClock $clock,
        private readonly ReportCache $cache,
    ) {}

    /**
     * Fill an empty database. Returns the totals per shift worked out here, independently of the report
     * query, so whoever runs it can check the report against them. Refunded (undo) sales are left out.
     *
     * @return array<int, array{gross: int, net: int, sales: int}>
     */
    public function seed(CarbonImmutable $now): array
    {
        if (filled(config('fansapi.key'))) {
            throw new RuntimeException('FANSAPI_KEY is set. Demo data is for running without a fansapi key: clear the key in .env first.');
        }

        if ($this->accounts->any()) {
            throw new RuntimeException('The database already has accounts. Demo data only goes into an empty database: run "sail artisan migrate:fresh" first.');
        }

        $this->random = new Randomizer(new Mt19937(2026)); // seeded, so every run gives a similar mix
        $from = $this->clock->window($now, config()->integer('fansapi.report_days'))->startsAt;
        $span = max(1, $now->getTimestamp() - $from->getTimestamp());
        $ids = array_map(fn (int $i): string => sprintf('demo_%02d', $i), range(1, self::MODELS));

        $this->accounts->syncDirectory(
            array_map(fn (string $id): AccountData => new AccountData($id, 'Demo model '.substr($id, 5), true), $ids),
            [],
        );

        $totals = [];
        foreach (Shift::cases() as $shift) {
            $totals[$shift->value] = ['gross' => 0, 'net' => 0, 'sales' => 0];
        }

        foreach ($ids as $id) {
            $account = $this->accounts->findByExternalId($id) ?? throw new LogicException("Demo account {$id} was not stored.");
            $transactions = [];

            for ($n = 0, $count = $this->random->getInt(60, 240); $n < $count; $n++) {
                $sale = $this->sale("{$id}_{$n}", $from->addSeconds($this->random->getInt(0, $span)));
                $transactions[] = $sale;

                if ($sale->status !== Sale::STATUS_REVERSED) {
                    $shift = $this->clock->slotFor($sale->soldAt)->shift->value;
                    $totals[$shift]['gross'] += $sale->grossCents;
                    $totals[$shift]['net'] += $sale->netCents;
                    $totals[$shift]['sales']++;
                }
            }

            $this->sales->upsert($this->mapper->rows($account, $transactions));
        }

        $this->cache->forget();

        return $totals;
    }

    private function sale(string $id, CarbonImmutable $soldAt): TransactionData
    {
        $roll = $this->random->getInt(1, 100);
        foreach (self::TYPES as $type => [$share, $min, $max]) {
            $roll -= $share;
            if ($roll <= 0) {
                break;
            }
        }

        $gross = $this->random->getInt($min, $max);
        $net = intdiv($gross * 4, 5); // fansapi keeps 20%
        $status = $this->random->getInt(1, 100) === 1 ? Sale::STATUS_REVERSED : 'done';

        return new TransactionData($id, $gross, $net, $gross - $net, 0, 0, 'USD', $type, $status, $soldAt);
    }
}
