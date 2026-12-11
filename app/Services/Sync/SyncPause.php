<?php

declare(strict_types=1);

namespace App\Services\Sync;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;

/** The out-of-credits switch (R13). It expires on its own, and the next failure sets it again. */
final class SyncPause
{
    private const KEY = 'sync:paused-until';

    public function __construct(private readonly Cache $cache) {}

    public function pause(): void
    {
        $until = now()->addMinutes(config()->integer('fansapi.pause_minutes'));

        $this->cache->put(self::KEY, $until->toIso8601String(), $until);
    }

    public function pausedUntil(): ?CarbonImmutable
    {
        $value = $this->cache->get(self::KEY);
        $until = is_string($value) ? CarbonImmutable::parse($value) : null;

        return $until?->isFuture() ? $until : null;
    }

    public function isPaused(): bool
    {
        return $this->pausedUntil() !== null;
    }

    public function resume(): void
    {
        $this->cache->forget(self::KEY);
    }
}
