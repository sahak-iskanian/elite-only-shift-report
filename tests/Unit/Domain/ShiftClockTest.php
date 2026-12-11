<?php

declare(strict_types=1);

use App\Domain\Shift;
use App\Domain\ShiftClock;
use Carbon\CarbonImmutable;

it('puts each UTC instant in one New York shift and shift date', function (string $utc, Shift $shift, string $date) {
    $slot = (new ShiftClock('America/New_York'))->slotFor(CarbonImmutable::parse($utc, 'UTC'));

    expect([$slot->shift, $slot->date])->toBe([$shift, $date]);
})->with([
    'Shift 1 starts at 05:00' => ['2026-12-11 10:00:00', Shift::One, '2026-12-11'],
    '04:59:59 is still the night before' => ['2026-12-11 09:59:59', Shift::Three, '2026-12-10'],
    'Shift 2 starts at 13:00' => ['2026-12-11 18:00:00', Shift::Two, '2026-12-11'],
    '12:59:59 is Shift 1' => ['2026-12-11 17:59:59', Shift::One, '2026-12-11'],
    'Shift 3 starts at 21:00' => ['2026-12-12 02:00:00', Shift::Three, '2026-12-11'],
    '20:59:59 is Shift 2' => ['2026-12-12 01:59:59', Shift::Two, '2026-12-11'],
    '23:30 belongs to the night that started that day' => ['2026-12-12 04:30:00', Shift::Three, '2026-12-11'],
    '02:30 next morning belongs to the same night' => ['2026-12-12 07:30:00', Shift::Three, '2026-12-11'],
    'winter: 06:00 UTC is 01:00 New York' => ['2027-01-15 06:00:00', Shift::Three, '2027-01-14'],
    'summer: 06:00 UTC is 02:00 New York' => ['2026-07-15 06:00:00', Shift::Three, '2026-07-14'],
    'spring forward: 03:30 EDT is the night before' => ['2026-03-08 07:30:00', Shift::Three, '2026-03-07'],
    'spring forward: the 7-hour night ends at 04:59:59 EDT' => ['2026-03-08 08:59:59', Shift::Three, '2026-03-07'],
    'spring forward: Shift 1 starts at 05:00 EDT' => ['2026-03-08 09:00:00', Shift::One, '2026-03-08'],
    'fall back: first 01:30 (EDT)' => ['2026-11-01 05:30:00', Shift::Three, '2026-10-31'],
    'fall back: second 01:30 (EST)' => ['2026-11-01 06:30:00', Shift::Three, '2026-10-31'],
]);
