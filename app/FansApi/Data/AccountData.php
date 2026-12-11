<?php

declare(strict_types=1);

namespace App\FansApi\Data;

final readonly class AccountData
{
    public function __construct(
        public string $externalId,
        public string $displayName,
        public bool $isAuthenticated,
    ) {}

    /** @param array<string, mixed> $item */
    public static function fromApi(array $item): self
    {
        $id = (string) $item['id'];

        return new self($id, (string) ($item['display_name'] ?? $id), (bool) ($item['is_authenticated'] ?? false));
    }
}
