<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/** Converts the API's decimal amounts (JSON numbers or strings) to integer cents. */
final class Money
{
    public static function toCents(int|float|string $amount): int
    {
        $decimal = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);

        if (preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $decimal, $parts) !== 1) {
            throw new InvalidArgumentException("Not a decimal amount: [{$decimal}]");
        }

        $fraction = str_pad($parts[3] ?? '', 3, '0');
        $cents = (int) $parts[2] * 100 + (int) substr($fraction, 0, 2) + ((int) $fraction[2] >= 5 ? 1 : 0);

        return $parts[1] === '-' ? -$cents : $cents;
    }
}
