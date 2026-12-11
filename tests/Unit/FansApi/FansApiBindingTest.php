<?php

declare(strict_types=1);

use App\FansApi\FansApi;
use App\FansApi\HttpFansApi;

it('resolves the HTTP client from the settings', function () {
    expect(app(FansApi::class))->toBeInstanceOf(HttpFansApi::class);
});

it('refuses to build the client without an API key', function () {
    config(['fansapi.key' => '']);
    app()->forgetInstance(FansApi::class);

    expect(fn () => app(FansApi::class))->toThrow(RuntimeException::class, 'FANSAPI_KEY is not set');
});
