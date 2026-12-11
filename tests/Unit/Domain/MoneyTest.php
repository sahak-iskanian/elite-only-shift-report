<?php

declare(strict_types=1);

use App\Domain\Money;

it('converts API amounts to integer cents', function (int|float|string $amount, int $cents) {
    expect(Money::toCents($amount))->toBe($cents);
})->with([
    'decimal string' => ['19.99', 1999],
    'one decimal' => ['0.1', 10],
    'whole string' => ['7', 700],
    'float' => [19.99, 1999],
    'float with binary error' => [0.1 + 0.2, 30],
    'integer' => [30, 3000],
    'negative' => ['-3.50', -350],
    'third decimal rounds half up' => ['1928.485', 192849],
    'third decimal rounds down' => ['6.334', 633],
]);

it('rejects text that is not a decimal amount', function () {
    Money::toCents('12,50');
})->throws(InvalidArgumentException::class, 'Not a decimal amount: [12,50]');
