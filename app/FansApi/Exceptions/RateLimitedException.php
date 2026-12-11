<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** HTTP 429. Not charged by fansapi; the job waits and resumes without counting a failure. */
final class RateLimitedException extends FansApiException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct("fansapi rate limit reached; retry in {$retryAfterSeconds}s");
    }
}
