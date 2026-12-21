<?php

namespace App\Services\Clustering;

use App\Services\Points\PublicMapCache;
use App\Traits\GeoJson\CreateGeoJsonPoints;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class PublicClusters
{
    use CreateGeoJsonPoints;

    public function __construct(private ClusteringService $grid) {}

    /** Cache the exact response bytes. Only the local experiment needs the source rows. */
    public function snapshot(int $level, array $box = [], ?string $generation = null, int $year = 0): array
    {
        $bounds = $this->grid->bounds($box);
        $limit = (int) config('clustering.max_clusters_per_request');
        $summary = config('clustering.map_summary');
        $key = 'clusters:v5:g'.($generation ?? PublicMapCache::clusterVersion()).":geojson:$level:$limit:"
            .md5(json_encode([$bounds, $summary, $year]));

        return Cache::remember($key, config('clustering.cache_ttl', 300), function () use ($level, $bounds, $summary, $year) {
            $rows = $this->grid->visibleCells($level, $bounds, year: $year);
            $json = json_encode($this->createGeoJsonPoints('clusters', $rows, true), JSON_THROW_ON_ERROR);
            $result = ['json' => $json, 'etag' => md5($json)];
            if ($summary) {
                $result['cells'] = $rows;
            }

            return $result;
        });
    }

    /** At low zoom the browser fetches the capped world level once and then pans locally. */
    public function summaryCells(int $level, array $box, string $generation, int $year = 0): Collection
    {
        if (! in_array($level, config('clustering.zoom_levels.global'), true)) {
            return $this->snapshot($level, $box, $generation, $year)['cells'];
        }

        [$west, $south, $east, $north] = $this->grid->bounds($box);
        if ($west > 180 || $east < -180 || $south > $north) {
            return collect();
        }

        return $this->snapshot($level, [], $generation, $year)['cells']->filter(fn ($row) =>
            $row->lat >= $south && $row->lat <= $north && ($west > $east
                ? $row->lon >= $west || $row->lon <= $east
                : $row->lon >= $west && $row->lon <= $east)
        );
    }
}
