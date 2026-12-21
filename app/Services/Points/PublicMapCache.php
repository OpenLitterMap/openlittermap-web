<?php

namespace App\Services\Points;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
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

    /** Client revalidation applies to the point box only, never a shared cluster index. */
    public static function summary(string $scope, Closure $load, bool $refresh = false): array
    {
        $key = 'map:summary:v2:g'.self::version().':'.$scope;
        if (! $refresh && ($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        $lock = Cache::lock($key.':build', 30)->betweenBlockedAttemptsSleepFor(25);
        try {
            // A refresh already in flight satisfies other callers waiting for it.
            if ($refresh) {
                $fresh = $lock->get(function () use ($key, $load) {
                    $value = $load();
                    Cache::put($key, $value, self::TTL);

                    return $value;
                });
                if ($fresh !== false) {
                    return $fresh;
                }
            }

            return $lock->block(6, fn () => Cache::remember($key, self::TTL, $load));
        } catch (LockTimeoutException) {
            abort(503, 'Map summary is being refreshed.', ['Retry-After' => '2']);
        }
    }

    /** Never block public map reads on the summary builder or an initialization lock. */
    public static function version(): string
    {
        $version = Cache::get(self::KEY);
        if ($version !== null) {
            return $version;
        }

        // A positive TTL selects Laravel's atomic add on Redis. Only a cold key
        // needs this expiry. Invalidation replaces it with a fresh permanent UUID.
        $candidate = (string) Str::uuid();
        Cache::add(self::KEY, $candidate, 30 * 86400);

        return Cache::get(self::KEY) ?? $candidate;
    }

    /**
     * Start a new generation so responses cached before a withdrawal are never read again.
     */
    public static function invalidate(): void
    {
        Cache::forever(self::KEY, (string) Str::uuid());
    }
}
