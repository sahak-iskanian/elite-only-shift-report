<?php

declare(strict_types=1);

use App\FansApi\Exceptions\FansApiException;
use App\Models\Account;
use App\Services\Sync\AccountDirectoryService;

it('stores the connected accounts', function () {
    fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea', authenticated: false);

    expect(app(AccountDirectoryService::class)->refresh())->toBe(2)
        ->and(Account::query()->orderBy('external_id')->pluck('is_authenticated', 'external_id')->all())
        ->toBe(['acct_a' => true, 'acct_b' => false]);
});

it('narrows the scope to the allow-list', function () {
    config(['fansapi.accounts' => ['acct_b']]);
    fakeFansApi()->addAccount('acct_a', 'Ava')->addAccount('acct_b', 'Bea');

    app(AccountDirectoryService::class)->refresh();

    expect(Account::query()->where('in_scope', true)->pluck('external_id')->all())->toBe(['acct_b']);
});

it('keeps the current list when the API returns no accounts', function () {
    Account::factory()->create(['external_id' => 'acct_a']);
    fakeFansApi();

    expect(fn () => app(AccountDirectoryService::class)->refresh())->toThrow(FansApiException::class, 'no accounts')
        ->and(Account::sole()->in_scope)->toBeTrue();
});
