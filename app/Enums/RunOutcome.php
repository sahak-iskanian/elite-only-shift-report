<?php

declare(strict_types=1);

namespace App\Enums;

enum RunOutcome: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case RateLimited = 'rate_limited';
}
