<?php

declare(strict_types=1);

namespace App\Domain;

/** The three chatter shifts, in New York wall-clock time. Each starts inclusive and ends exclusive. */
enum Shift: int
{
    case One = 1;
    case Two = 2;
    case Three = 3;

    public static function forHour(int $hour): self
    {
        return match (true) {
            $hour >= 5 && $hour < 13 => self::One,
            $hour >= 13 && $hour < 21 => self::Two,
            default => self::Three,
        };
    }

    public function hours(): string
    {
        return match ($this) {
            self::One => '5am–1pm',
            self::Two => '1pm–9pm',
            self::Three => '9pm–5am',
        };
    }
}
