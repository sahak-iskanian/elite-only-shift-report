<?php

declare(strict_types=1);

namespace App\Domain;

use Carbon\CarbonImmutable;

/** The report covers shift dates firstDate..lastDate; startsAt is 05:00 New York on firstDate, in UTC (R4). */
final readonly class ReportWindow
{
    public function __construct(
        public string $firstDate,
        public string $lastDate,
        public CarbonImmutable $startsAt,
    ) {}

    /**
     * The range the change detector asks the analytics about. Its end is fixed relative to its start,
     * so it moves once a day (when firstDate moves) and that move triggers the daily sweep.
     */
    public function analyticsRange(int $spanDays): DateRange
    {
        return DateRange::startingAt($this->firstDate, $spanDays);
    }
}
