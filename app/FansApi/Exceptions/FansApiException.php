<?php

declare(strict_types=1);

namespace App\FansApi\Exceptions;

use RuntimeException;

/** Base type. Used directly for a request the API rejected that retrying cannot fix. */
class FansApiException extends RuntimeException {}
