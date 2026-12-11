<?php

declare(strict_types=1);

namespace App\FansApi\Data;

use App\FansApi\Exceptions\TransientApiException;
use Carbon\CarbonImmutable;

final readonly class TransactionPage
{
    /** @param list<TransactionData> $items newest first */
    public function __construct(
        public array $items,
        public bool $hasMore,
        public ?int $nextMarker,
        public int $creditsUsed,
    ) {}

    /**
     * A body without a list (a maintenance page, an error envelope) must fail and be retried,
     * never pass as an empty page: an empty last page completes the walk and moves the watermark.
     *
     * @param  array<mixed>  $body
     */
    public static function fromApi(array $body): self
    {
        $data = $body['data'] ?? null;
        if (! is_array($data) || ! is_array($data['list'] ?? null)) {
            throw new TransientApiException('fansapi returned a transaction page without data.list');
        }

        $hasMore = (bool) ($data['hasMore'] ?? false);
        $nextMarker = isset($data['nextMarker']) ? (int) $data['nextMarker'] : null;
        if ($hasMore && $nextMarker === null) {
            throw new TransientApiException('fansapi reported more transactions without a nextMarker');
        }

        return new self(
            items: array_map(TransactionData::fromApi(...), array_values(array_filter($data['list'], 'is_array'))),
            hasMore: $hasMore,
            nextMarker: $nextMarker,
            // Every transaction page is charged; the API reports the cost in _meta.
            creditsUsed: (int) ($body['_meta']['_credits']['used'] ?? 1),
        );
    }

    public function newestSoldAt(): ?CarbonImmutable
    {
        $newest = null;
        foreach ($this->items as $item) {
            if ($newest === null || $item->soldAt->gt($newest)) {
                $newest = $item->soldAt;
            }
        }

        return $newest;
    }
}
