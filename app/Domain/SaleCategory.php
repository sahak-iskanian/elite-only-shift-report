<?php

declare(strict_types=1);

namespace App\Domain;

enum SaleCategory: string
{
    case Subscriptions = 'subscriptions';
    case Tips = 'tips';
    case PpvMessages = 'ppv_messages';
    case Other = 'other';

    /** An unrecognised type counts as other and is never dropped (R3). */
    public static function fromApiType(string $type): self
    {
        return match ($type) {
            'new_subscription', 'recurring_subscription' => self::Subscriptions,
            'tip' => self::Tips,
            'message' => self::PpvMessages,
            default => self::Other,
        };
    }
}
