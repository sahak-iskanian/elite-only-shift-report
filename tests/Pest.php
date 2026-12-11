<?php

declare(strict_types=1);

use App\FansApi\FansApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeFansApi;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Unit', 'Feature');

pest()->use(RefreshDatabase::class)->in('Feature');

/** Replace the API gateway with an in-memory fake for this test. */
function fakeFansApi(): FakeFansApi
{
    $fake = new FakeFansApi;
    app()->instance(FansApi::class, $fake);

    return $fake;
}
