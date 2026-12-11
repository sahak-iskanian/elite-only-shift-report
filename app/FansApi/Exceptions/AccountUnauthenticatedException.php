<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** One OnlyFans account lost its session. That account is skipped until it is authenticated again (R13). */
final class AccountUnauthenticatedException extends FansApiException {}
