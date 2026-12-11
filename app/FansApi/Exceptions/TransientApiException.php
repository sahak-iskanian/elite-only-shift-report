<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

/** A 5xx, a timeout or a dropped connection: worth retrying (R11). */
final class TransientApiException extends FansApiException {}
