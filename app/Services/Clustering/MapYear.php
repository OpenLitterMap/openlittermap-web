<?php

namespace App\Services\Clustering;

use Illuminate\Database\Eloquent\Builder as Eloquent;
use Illuminate\Database\Query\Builder;

/** Calendar years in photos.datetime, without applying the viewer's time zone. */
final class MapYear
{
    public const FIRST = 2017;

    public static function current(): int
    {
        return now('UTC')->year;
    }

    public static function maintains(): bool
    {
        return in_array(config('clustering.years'), ['build', 'on'], true);
    }

    public static function visible(): bool
    {
        return config('clustering.years') === 'on';
    }

    public static function rule(bool $nullable = false): string
    {
        $presence = $nullable ? 'nullable' : 'sometimes|required';

        return $presence.'|integer|digits:4|between:'.self::FIRST.','.self::current();
    }

    /** @return array{string, string} Inclusive start and exclusive end. */
    public static function range(int $first, ?int $last = null): array
    {
        return ["$first-01-01", (($last ?? $first) + 1).'-01-01'];
    }

    public static function filter(Builder|Eloquent $photos, int $year): void
    {
        [$start, $end] = self::range($year);
        $photos->where('photos.datetime', '>=', $start)->where('photos.datetime', '<', $end);
    }
}
