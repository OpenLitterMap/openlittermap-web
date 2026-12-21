<?php

namespace App\Services\Points;

use Illuminate\Support\Facades\Cache;

class PublicMapCache
{
    private const KEY = 'map:public:version';

    /**
     * The generation embedded in every cached public map response key.
     */
    public static function version(): int
    {
        return (int) Cache::get(self::KEY, 1);
    }

    /**
     * Start a new generation so responses cached before a withdrawal are never read again.
     */
    public static function invalidate(): void
    {
        Cache::forever(self::KEY, self::version() + 1);
    }
}
