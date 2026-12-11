<?php

declare(strict_types=1);

use App\Domain\DateRange;
use App\FansApi\Data\AnalyticsSummary;
use App\Models\Account;

it('reads the analytics snapshot back exactly as it was written', function () {
    $snapshot = (new AnalyticsSummary(new DateRange('2026-11-12', '2027-01-10'), 207, 9, 25, 964233, 771385))->toArray();

    $account = Account::factory()->create(['analytics_snapshot' => $snapshot])->fresh();

    expect($account->analytics_snapshot)->toBe($snapshot);
});
