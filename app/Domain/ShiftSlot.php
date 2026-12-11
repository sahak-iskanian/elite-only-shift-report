<?php

declare(strict_types=1);

namespace App\Domain;

/** Where one sale lands: a shift and the New York date that shift started on. */
final readonly class ShiftSlot
{
    public function __construct(
        public Shift $shift,
        public string $date,
    ) {}
}
