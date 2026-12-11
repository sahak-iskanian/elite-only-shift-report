<?php

declare(strict_types=1);

use App\Domain\Shift;

it('maps each New York hour to its shift', function (int $hour, Shift $shift) {
    expect(Shift::forHour($hour))->toBe($shift);
})->with([
    [0, Shift::Three], [4, Shift::Three], [5, Shift::One], [12, Shift::One],
    [13, Shift::Two], [20, Shift::Two], [21, Shift::Three], [23, Shift::Three],
]);

it('describes each shift in New York hours', function () {
    expect(array_map(fn (Shift $shift) => $shift->hours(), Shift::cases()))
        ->toBe(['5am–1pm', '1pm–9pm', '9pm–5am']);
});
