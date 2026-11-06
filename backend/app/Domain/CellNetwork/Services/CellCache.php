<?php

namespace App\Domain\CellNetwork\Services;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Cached cell-location responses. Every key carries a version that a finished import bumps, so all of them go stale
 * at once without needing tagged caches.
 */
class CellCache
{
    private const VERSION_KEY = 'cells:version';

    public function remember(string $key, array $params, Closure $callback): mixed
    {
        ksort($params);
        $version = (int) Cache::get(self::VERSION_KEY, 0);

        return Cache::remember(
            "cells:v{$version}:{$key}:".sha1(json_encode($params)),
            (int) config('opencellid.api_limits.cache_seconds'),
            $callback,
        );
    }

    public function invalidate(): void
    {
        Cache::forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 0) + 1);
    }
}
