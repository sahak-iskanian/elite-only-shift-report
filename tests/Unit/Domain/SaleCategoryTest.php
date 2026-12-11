<?php

declare(strict_types=1);

use App\Domain\SaleCategory;

it('maps API transaction types to report categories', function (string $type, SaleCategory $category) {
    expect(SaleCategory::fromApiType($type))->toBe($category);
})->with([
    ['new_subscription', SaleCategory::Subscriptions],
    ['recurring_subscription', SaleCategory::Subscriptions],
    ['tip', SaleCategory::Tips],
    ['message', SaleCategory::PpvMessages],
    ['post', SaleCategory::Other],
    ['stream', SaleCategory::Other],
    ['other', SaleCategory::Other],
    ['something_new', SaleCategory::Other],
]);
