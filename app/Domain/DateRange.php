<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/** Whole UTC days, both ends inclusive — how the fansapi analytics read dates (A11). */
final readonly class DateRange
{
    public function __construct(
        public string $from,
        public string $to,
    ) {}

    public static function startingAt(string $from, int $days): self
    {
        return new self($from, CarbonImmutable::parse($from, 'UTC')->addDays($days - 1)->format('Y-m-d'));
    }

    public function equals(self $other): bool
    {
        return $this->from === $other->from && $this->to === $other->to;
    }

    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from, 'UTC');
    }

    public function endsBefore(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to, 'UTC')->addDay();
    }
}
