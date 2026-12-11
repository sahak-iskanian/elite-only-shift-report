<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\DateRange;
use App\Domain\Money;

/**
 * The free summary for one or more accounts over a range. Totals include reversed sales (A12).
 * A new sale moves the totals, a payout moves succeeded, a refund moves refunded.
 */
final readonly class AnalyticsSummary
{
    public function __construct(
        public DateRange $range,
        public int $succeeded,
        public int $refunded,
        public int $disputed,
        public int $grossCents,
        public int $netCents,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromApi(array $data, DateRange $range): self
    {
        return new self(
            range: $range,
            succeeded: (int) ($data['succeeded_count'] ?? 0),
            refunded: (int) ($data['refunded_count'] ?? 0),
            disputed: (int) ($data['disputed_count'] ?? 0),
            grossCents: Money::toCents($data['total_gross'] ?? 0),
            netCents: Money::toCents($data['total_net'] ?? 0),
        );
    }

    /** @param iterable<self> $summaries */
    public static function sum(DateRange $range, iterable $summaries): self
    {
        [$succeeded, $refunded, $disputed, $gross, $net] = [0, 0, 0, 0, 0];
        foreach ($summaries as $summary) {
            $succeeded += $summary->succeeded;
            $refunded += $summary->refunded;
            $disputed += $summary->disputed;
            $gross += $summary->grossCents;
            $net += $summary->netCents;
        }

        return new self($range, $succeeded, $refunded, $disputed, $gross, $net);
    }

    /**
     * Whether the sales behind two summaries differ: a new sale, a refund or a dispute, or another range.
     * The succeeded count is left out: a payout moves a sale from loading to done, which the report
     * does not distinguish and an incremental walk could not see anyway.
     */
    public function salesDiffer(self $other): bool
    {
        return ! $this->range->equals($other->range)
            || $this->grossCents !== $other->grossCents
            || $this->netCents !== $other->netCents
            || $this->reversalsDiffer($other);
    }

    public function reversalsDiffer(self $other): bool
    {
        return $this->refunded !== $other->refunded || $this->disputed !== $other->disputed;
    }

    /** @return array{from: string, to: string, succeeded: int, refunded: int, disputed: int, gross_cents: int, net_cents: int} */
    public function toArray(): array
    {
        return [
            'from' => $this->range->from,
            'to' => $this->range->to,
            'succeeded' => $this->succeeded,
            'refunded' => $this->refunded,
            'disputed' => $this->disputed,
            'gross_cents' => $this->grossCents,
            'net_cents' => $this->netCents,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            new DateRange((string) $data['from'], (string) $data['to']),
            (int) $data['succeeded'],
            (int) $data['refunded'],
            (int) $data['disputed'],
            (int) $data['gross_cents'],
            (int) $data['net_cents'],
        );
    }
}
