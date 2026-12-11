<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\Domain\Money;
use App\FansApi\Exceptions\FansApiException;
use Carbon\CarbonImmutable;

/** One sale as the sync needs it. The fan object and description are dropped here (R14, KTD10). */
final readonly class TransactionData
{
    public function __construct(
        public string $externalId,
        public int $grossCents,
        public int $netCents,
        public int $feeCents,
        public int $vatCents,
        public int $taxCents,
        public string $currency,
        public string $type,
        public string $status,
        public CarbonImmutable $soldAt,
    ) {}

    /** @param array<string, mixed> $item */
    public static function fromApi(array $item): self
    {
        if (! isset($item['id'], $item['createdAt'])) {
            throw new FansApiException('fansapi returned a transaction without an id or createdAt');
        }

        return new self(
            externalId: (string) $item['id'],
            grossCents: Money::toCents($item['amount'] ?? 0),
            netCents: Money::toCents($item['net'] ?? 0),
            feeCents: Money::toCents($item['fee'] ?? 0),
            vatCents: Money::toCents($item['vatAmount'] ?? 0),
            taxCents: Money::toCents($item['taxAmount'] ?? 0),
            currency: strtoupper((string) ($item['currency'] ?? 'USD')),
            type: (string) ($item['type'] ?? 'other'),
            status: (string) ($item['status'] ?? 'unknown'),
            soldAt: CarbonImmutable::parse((string) $item['createdAt'])->utc(),
        );
    }
}
