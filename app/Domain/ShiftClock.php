<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/**
 * The single place that turns an instant into a shift (KTD5).
 * Shift dates start at 05:00 New York, so a Shift 3 sale after midnight belongs to the previous date.
 */
final class ShiftClock
{
    private const DAY_STARTS_AT_HOUR = 5;

    public function __construct(private readonly string $timezone) {}

    public function slotFor(CarbonImmutable $instant): ShiftSlot
    {
        $local = $instant->setTimezone($this->timezone);
        $date = $local->format('Y-m-d');

        if ($local->hour < self::DAY_STARTS_AT_HOUR) {
            // Calendar arithmetic on a plain date, so daylight saving cannot shift it.
            $date = CarbonImmutable::parse($date, 'UTC')->subDay()->format('Y-m-d');
        }

        return new ShiftSlot(Shift::forHour($local->hour), $date);
    }

    public function window(CarbonImmutable $now, int $days): ReportWindow
    {
        $lastDate = $this->slotFor($now)->date;
        $firstDate = CarbonImmutable::parse($lastDate, 'UTC')->subDays($days - 1)->format('Y-m-d');
        $startsAt = CarbonImmutable::parse($firstDate, $this->timezone)->setTime(self::DAY_STARTS_AT_HOUR, 0)->utc();

        return new ReportWindow($firstDate, $lastDate, $startsAt);
    }
}
