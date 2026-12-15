<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Versioned keys for cached doctor listings. The cache store has no wildcard
 * delete, so changing the version is what invalidates every page and search.
 */
class DoctorCache
{
    private const VERSION_KEY = 'doctors_cache_version';

    public static function key(string $name): string
    {
        $version = Cache::rememberForever(self::VERSION_KEY, fn () => Str::random(8));

        return "doctors_{$version}_{$name}";
    }

    public static function flush(): void
    {
        Cache::forever(self::VERSION_KEY, Str::random(8));
    }
}
