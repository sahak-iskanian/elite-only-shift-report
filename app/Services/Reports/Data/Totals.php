<?php

declare(strict_types=1);

namespace App\Services\Reports\Data;

use App\Domain\SaleCategory;

/** Gross, net and sale count, overall and per category. Filled by the builder, read-only afterwards. */
final class Totals
{
    private int $gross = 0;

    private int $net = 0;

    private int $sales = 0;

    /** @var array<string, array{gross: int, net: int, sales: int}> */
    private array $byCategory = [];

    public function add(SaleCategory $category, int $gross, int $net, int $sales): void
    {
        $this->gross += $gross;
        $this->net += $net;
        $this->sales += $sales;

        $current = $this->byCategory[$category->value] ?? ['gross' => 0, 'net' => 0, 'sales' => 0];
        $this->byCategory[$category->value] = [
            'gross' => $current['gross'] + $gross,
            'net' => $current['net'] + $net,
            'sales' => $current['sales'] + $sales,
        ];
    }

    public function gross(): int
    {
        return $this->gross;
    }

    public function net(): int
    {
        return $this->net;
    }

    public function sales(): int
    {
        return $this->sales;
    }

    /** @return array<string, array{gross: int, net: int, sales: int}> every category in a fixed order, zeros included */
    public function categories(): array
    {
        $all = [];
        foreach (SaleCategory::cases() as $category) {
            $all[$category->value] = $this->byCategory[$category->value] ?? ['gross' => 0, 'net' => 0, 'sales' => 0];
        }

        return $all;
    }

    /** Ranking for "most profitable" (R5): gross first, net breaks a tie. */
    public function compareTo(self $other): int
    {
        return [$this->gross, $this->net] <=> [$other->gross, $other->net];
    }
}
