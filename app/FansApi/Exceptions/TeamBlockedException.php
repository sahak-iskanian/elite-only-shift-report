<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** The whole team cannot use the API: out of credits or the key was rejected. All syncing pauses (R13). */
final class TeamBlockedException extends FansApiException
{
    public static function outOfCredits(): self
    {
        return new self('fansapi credits are exhausted (HTTP 402)');
    }

    public static function keyRejected(int $status): self
    {
        return new self("fansapi rejected the API key (HTTP {$status})");
    }
}
