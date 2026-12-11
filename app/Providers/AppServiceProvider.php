<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\ShiftClock;
use App\FansApi\FansApi;
use App\FansApi\HttpFansApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ShiftClock::class, fn () => new ShiftClock(config()->string('fansapi.timezone')));

        $this->app->singleton(FansApi::class, function (): FansApi {
            $key = (string) config('fansapi.key');

            if ($key === '') {
                throw new RuntimeException('FANSAPI_KEY is not set. Add it to .env.');
            }

            return new HttpFansApi(
                baseUrl: config()->string('fansapi.base_url'),
                key: $key,
                timeoutSeconds: config()->integer('fansapi.timeout_seconds'),
                pageSize: config()->integer('fansapi.page_size'),
                concurrency: config()->integer('fansapi.summary_concurrency'),
            );
        });
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
