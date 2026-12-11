<?php

declare(strict_types=1);

arch('domain rules use no framework code')
    ->expect('App\Domain')
    ->not->toUse('Illuminate');

arch('entry points delegate to services')
    ->expect(['App\Http\Controllers', 'App\Console\Commands', 'App\Jobs'])
    ->not->toUse(['App\Repositories', 'App\Models', 'Illuminate\Support\Facades\DB']);

arch('only repositories build database queries')
    ->expect(['App\Services', 'App\Http', 'App\Console', 'App\Jobs', 'App\FansApi', 'App\Domain'])
    ->not->toUse(['Illuminate\Database\Eloquent\Builder', 'Illuminate\Database\Query\Builder']);

arch('the API gateway knows nothing about storage')
    ->expect('App\FansApi')
    ->not->toUse(['App\Models', 'App\Repositories', 'App\Services']);

arch('repositories do not call the API, services or HTTP')
    ->expect('App\Repositories')
    ->not->toUse(['App\FansApi\FansApi', 'App\Services', 'Illuminate\Support\Facades\Http']);

arch('API data objects are immutable')
    ->expect('App\FansApi\Data')
    ->toBeReadonly();

arch('no debugging leftovers')->preset()->php();

arch('no insecure functions')->preset()->security();
