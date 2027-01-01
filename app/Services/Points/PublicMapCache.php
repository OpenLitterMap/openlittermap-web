<?php

namespace App\Services\Points;

use App\Enums\LocationType;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PublicMapCache
{
    private const string KEY = 'map:public:version';
    private const string CLUSTER_KEY = 'map:clusters:revision';
    private const int TTL = 120;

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
    public static function summary(string $scope, Closure $load, bool $refresh = false, ?string $generation = null): array
    {
        $key = 'map:summary:v2:g'.($generation ?? self::version()).':'.$scope;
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
        return self::generation(self::KEY);
    }

    public static function locationTagPrefix(LocationType $type, int $id): string
    {
        $key = self::locationTagKey($type, $id);

        return $key.':g'.self::generation($key, 3600);
    }

    private static function locationTagKey(LocationType $type, int $id): string
    {
        return 'tags:public:'.$type->scopePrefix($id);
    }

    public static function clusterVersion(): string
    {
        return self::version().':r'.self::generation(self::CLUSTER_KEY);
    }

    public static function refreshClusters(): void
    {
        if (! Cache::forever(self::CLUSTER_KEY, (string) Str::uuid())) {
            throw new \RuntimeException('Could not rotate the cluster cache revision.');
        }
    }

    private static function generation(string $key, int $ttl = 30 * 86400): string
    {
        $version = Cache::get($key);
        if ($version !== null) {
            return $version;
        }

        // Atomic add gives concurrent cold reads the same UUID.
        $candidate = (string) Str::uuid();
        Cache::add($key, $candidate, $ttl);

        return Cache::get($key) ?? $candidate;
    }

    /**
     * Start a new generation so responses cached before a withdrawal are never read again.
     */
    public static function invalidate(iterable $withdrawnPhotos = []): void
    {
        Cache::forever(self::KEY, (string) Str::uuid());

        // Identity-only changes affect the map but leave all location counts intact.
        $keys = [];
        foreach ($withdrawnPhotos as $photo) {
            foreach ([LocationType::Country, LocationType::State, LocationType::City] as $type) {
                $id = $photo[$type->dbColumn()] ?? null;
                if ($id) {
                    $keys[self::locationTagKey($type, $id)] = true;
                }
            }
        }

        // A subsequent read creates a fresh UUID even if a stale build is in flight.
        foreach (array_keys($keys) as $key) {
            Cache::forget($key);
        }
    }
}
