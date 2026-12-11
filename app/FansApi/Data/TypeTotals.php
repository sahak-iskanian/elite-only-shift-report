<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\Money;

final readonly class TypeTotals
{
    public function __construct(
        public int $sales,
        public int $grossCents,
        public int $netCents,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromApi(array $data): self
    {
        return new self((int) ($data['count'] ?? 0), Money::toCents($data['gross'] ?? 0), Money::toCents($data['net'] ?? 0));
    }

    public function equals(self $other): bool
    {
        return $this->sales === $other->sales
            && $this->grossCents === $other->grossCents
            && $this->netCents === $other->netCents;
    }
}
