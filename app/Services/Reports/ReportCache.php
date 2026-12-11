<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;

/** The one cache entry the report endpoint reads (KTD9). A successful sync clears it. */
final class ReportCache
{
    private const KEY = 'report:shift';

    private const TTL_SECONDS = 60;

    public function __construct(private readonly Cache $cache) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function remember(Closure $build): mixed
    {
        return $this->cache->remember(self::KEY, self::TTL_SECONDS, $build);
    }

    public function forget(): void
    {
        $this->cache->forget(self::KEY);
    }
}
