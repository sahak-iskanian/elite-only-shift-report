<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\Domain\ShiftClock;
use Carbon\CarbonImmutable;

it('covers the 30 most recent shift dates, starting at 05:00 New York on the oldest', function (string $nowUtc, string $first, string $last, string $startsAt) {
    $window = (new ShiftClock('America/New_York'))->window(CarbonImmutable::parse($nowUtc, 'UTC'), 30);

    expect([$window->firstDate, $window->lastDate, $window->startsAt->toIso8601String()])
        ->toBe([$first, $last, $startsAt]);
})->with([
    '10:00 New York' => ['2026-12-11 15:00:00', '2026-11-12', '2026-12-11', '2026-11-12T10:00:00+00:00'],
    '02:00 New York is still the previous shift date' => ['2026-12-11 07:00:00', '2026-11-11', '2026-12-10', '2026-11-11T10:00:00+00:00'],
    'window that starts before the clocks went back' => ['2026-11-20 15:00:00', '2026-10-22', '2026-11-20', '2026-10-22T09:00:00+00:00'],
]);

it('gives the analytics range: the first window date plus a fixed span', function () {
    $window = (new ShiftClock('America/New_York'))->window(CarbonImmutable::parse('2026-12-11 15:00:00', 'UTC'), 30);

    expect($window->analyticsRange(60))->toEqual(new DateRange('2026-11-12', '2027-01-10'));
});

it('turns a date range into UTC bounds, end exclusive', function () {
    $range = new DateRange('2026-12-01', '2026-12-10');

    expect($range->startsAt()->toIso8601String())->toBe('2026-12-01T00:00:00+00:00')
        ->and($range->endsBefore()->toIso8601String())->toBe('2026-12-11T00:00:00+00:00')
        ->and($range->equals(new DateRange('2026-12-01', '2026-12-10')))->toBeTrue()
        ->and($range->equals(new DateRange('2026-12-02', '2026-12-10')))->toBeFalse();
});
