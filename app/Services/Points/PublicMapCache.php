<?php

namespace App\Services\Points;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PublicMapCache
{
    private const KEY = 'map:public:version';
    private const TTL = 120;

    /** A photo link revalidates the box and drawer together, even on a cache hit. */
    public static function remember(Request $request, string $key, Closure $load): array
    {
        if ($request->headers->hasCacheControlDirective('no-cache')) {
            $data = $load();
            Cache::put($key, $data, self::TTL);

            return $data;
        }

        return Cache::remember($key, self::TTL, $load);
    }

    /**
     * The generation embedded in every cached public map response key.
     */
    public static function version(): string
    {
        return Cache::rememberForever(self::KEY, fn () => (string) Str::uuid());
    }

    /**
     * Start a new generation so responses cached before a withdrawal are never read again.
     */
    public static function invalidate(): void
    {
        Cache::forever(self::KEY, (string) Str::uuid());
    }
}
