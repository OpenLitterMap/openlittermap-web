<?php

namespace App\Services\Clustering;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Rebuild one public world (all time or a single year) from every physical zoom 8 row, without an API cap. */
class WorldClusterRollup
{
    private const int SOURCE = 8;
    private const float TOLERANCE = 1e-7;

    public function __construct(private ClusteringService $grid) {}

    private function sourceIndex(int $year): string
    {
        return $year ? 'clusters_year_zoom_index' : 'idx_team_zoom';
    }

    private function source(int $year = 0): Builder
    {
        return DB::table('clusters')->forceIndex($this->sourceIndex($year))
            ->where('team_id', 0)->where('zoom', self::SOURCE)->where('year', $year)
            ->select(['tile_key', 'point_count', 'lat', 'lon', 'grid_size']);
    }

    private function world(int $year = 0): Builder
    {
        return DB::table('clusters')->where('team_id', 0)->where('year', $year)
            ->where('tile_key', config('clustering.global_tile_key'))
            ->whereIn('zoom', config('clustering.zoom_levels.global'));
    }

    public function lockingPlan(int $year = 0): object
    {
        $query = $this->source($year)->lock('FOR SHARE');

        return DB::selectOne('EXPLAIN '.$query->toSql(), $query->getBindings());
    }

    /** @return array<int, int> Number of physical tiles per world cell, by zoom. */
    private function ratios(float $tile): array
    {
        $levels = config('clustering.zoom_levels.global');
        if ($tile <= 0 || fmod(180, $tile) != 0 || (int) config('clustering.min_cluster_size') !== 1
            || ! in_array(self::SOURCE, config('clustering.zoom_levels.tile'), true)
            || ! $levels || array_intersect($levels, config('clustering.zoom_levels.tile'))) {
            throw new RuntimeException('Incompatible world or tile configuration.');
        }

        $ratios = [];
        foreach ($levels as $zoom) {
            $grid = (float) config("clustering.grid_sizes.$zoom");
            if ($grid < $tile || fmod($grid, $tile) != 0) {
                throw new RuntimeException("World grid at zoom $zoom does not align with physical tiles.");
            }
            $ratios[$zoom] = (int) ($grid / $tile);
        }

        return $ratios;
    }

    private function candidate(bool $lock = false, bool $audit = false, int $year = 0): array
    {
        $tile = (float) config('clustering.tile_size');
        $ratios = $this->ratios($tile);
        $width = (int) (360 / $tile);
        $size = (float) config('clustering.grid_sizes.'.self::SOURCE);
        $sentinel = config('clustering.global_tile_key');
        $cells = [];
        $query = $this->source($year);
        if ($lock) {
            $query->lock('FOR SHARE');
        }

        foreach ($query->get() as $row) {
            $key = (int) $row->tile_key;
            $count = (int) $row->point_count;
            if ($key < 0 || $key >= $width * ($width / 2) || $count < 1 || (float) $row->grid_size !== $size) {
                throw new RuntimeException('Invalid zoom 8 source. Check tile keys and rebuild the public baseline.');
            }
            // The 0.8° source grid puts +90° and +180° in their own cells even
            // though the physical tile key is clamped. The audit counts raw photos.
            if (! $audit && ($row->lat >= 90 || $row->lon >= 180)) {
                throw new RuntimeException('Exact north or east edge requires a world comparison.');
            }
            $tx = $key % $width;
            $ty = intdiv($key, $width);

            // Compute each level directly. The 2 and 5 degree grids do not nest.
            foreach ($ratios as $zoom => $ratio) {
                $x = intdiv($tx, $ratio);
                $y = intdiv($ty, $ratio);
                $id = "$zoom:$x:$y";
                $cells[$id] ??= [
                    'tile_key' => $sentinel, 'zoom' => $zoom, 'year' => $year, 'team_id' => 0,
                    'cell_x' => $x, 'cell_y' => $y, 'grid_size' => $ratio * $tile,
                    'point_count' => 0, 'lat' => 0.0, 'lon' => 0.0,
                ];
                $cells[$id]['point_count'] += $count;
                $cells[$id]['lat'] += $row->lat * $count;
                $cells[$id]['lon'] += $row->lon * $count;
            }
        }

        foreach ($cells as $id => $cell) {
            $cells[$id]['lat'] /= $cell['point_count'];
            $cells[$id]['lon'] /= $cell['point_count'];
        }

        return $cells;
    }

    private function keyed(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result["{$row->zoom}:{$row->cell_x}:{$row->cell_y}"] = (array) $row;
        }

        return $result;
    }

    /** Missing and extra are relative to the reference. Never use totals alone. */
    private function differences(array $reference, array $actual): array
    {
        $levels = [];
        foreach (config('clustering.zoom_levels.global') as $level) {
            $levels[$level] = ['missing' => 0, 'extra' => 0, 'changed' => 0, 'max_delta' => 0.0];
        }
        foreach ($reference as $key => $expected) {
            $level = $expected['zoom'];
            if (! isset($actual[$key])) {
                $levels[$level]['missing']++;
                continue;
            }

            $row = $actual[$key];
            $delta = max(abs($expected['lat'] - $row['lat']), abs($expected['lon'] - $row['lon']));
            $levels[$level]['max_delta'] = max($levels[$level]['max_delta'], $delta);
            if ($delta > self::TOLERANCE || $expected['point_count'] != $row['point_count']
                || $expected['grid_size'] != $row['grid_size']) {
                $levels[$level]['changed']++;
            }
        }
        foreach (array_diff_key($actual, $reference) as $row) {
            $levels[$row['zoom']]['extra']++;
        }

        return $levels;
    }

    private function differs(array $differences): bool
    {
        foreach ($differences as $level) {
            if ($level['missing'] || $level['extra'] || $level['changed']) {
                return true;
            }
        }

        return false;
    }

    /** Return true only if all four levels were replaced in a committed transaction. */
    public function publish(int $year = 0): bool
    {
        $preview = $this->candidate(year: $year);
        if (! $this->differs($this->differences($preview, $this->keyed($this->world($year)->get())))) {
            return false;
        }

        $plan = $this->lockingPlan($year);
        if ($plan->key !== $this->sourceIndex($year) || ! in_array($plan->type, ['ref', 'range'], true)) {
            throw new RuntimeException('Unsafe zoom 8 locking plan. Inspect clustering:update --explain.');
        }

        return DB::transaction(function () use ($year) {
            // The preview may already contain a withdrawn location. Never write it.
            $cells = $this->candidate(true, year: $year);
            if (DB::table('dirty_tiles')->where('attempts', '>', 0)->exists()) {
                throw new RuntimeException('Failed tiles prevent world publication.');
            }
            if (! $cells) {
                $photos = DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL);
                if ($year) {
                    MapYear::filter($photos, $year);
                }
                if ($photos->exists()) {
                    throw new RuntimeException('Cannot replace the world with an empty zoom 8 source.');
                }
            }
            if (! $this->differs($this->differences($cells, $this->keyed($this->world($year)->get())))) {
                return false;
            }

            $this->world($year)->delete();
            foreach (array_chunk($cells, 500) as $batch) {
                DB::table('clusters')->insert($batch);
            }

            return true;
        }, 3);
    }

    /** Expensive, read-only audit. The worker never runs the reference photo scans. */
    public function compare(?\Closure $beforeZoom = null): array
    {
        return DB::transaction(function () use ($beforeZoom) {
            $size = (float) config('clustering.tile_size');
            $this->ratios($size);
            $coverage = (array) DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL)
                ->selectRaw('COUNT(*) AS photos, COUNT(IF(tile_key IS NULL, 1, NULL)) AS missing_keys,
                    COUNT(IF(lat = 90, 1, NULL)) AS north_edge, COUNT(IF(lon = 180, 1, NULL)) AS east_edge,
                    COUNT(IF(lat IS NULL OR lon IS NULL OR ABS(lat)>90 OR ABS(lon)>180, 1, NULL)) AS invalid_coordinates,
                    COUNT(IF(tile_key <> FLOOR((lat + 90) / ?) * ? + FLOOR((lon + 180) / ?), 1, NULL)) AS wrong_keys',
                    [$size, (int) (360 / $size), $size])->first();
            $coverage['source_points'] = (int) $this->source()->sum('point_count');
            $queue = DB::table('dirty_tiles')->selectRaw('COUNT(*) AS pending, COUNT(IF(attempts > 0, 1, NULL)) AS failed')->first();
            $reference = [];
            foreach (config('clustering.zoom_levels.global') as $done => $zoom) {
                $beforeZoom?->__invoke($done, $zoom);
                [$sql, $bindings] = $this->grid->globalQuery($zoom);
                $reference += $this->keyed(DB::select($sql, $bindings));
            }

            $candidate = $this->differences($reference, $this->candidate(audit: true));
            $published = $this->differences($reference, $this->keyed($this->world()->get()));
            $invalid = $coverage['missing_keys'] || $coverage['wrong_keys'] || $coverage['north_edge']
                || $coverage['east_edge'] || $coverage['invalid_coordinates'] || $queue->failed;
            $drift = $coverage['photos'] != $coverage['source_points']
                || $this->differs($candidate) || $this->differs($published);
            $status = $invalid ? 'failed' : ($queue->pending ? 'backlog' : ($drift ? 'failed' : 'clean'));

            return compact('status', 'coverage', 'queue', 'candidate', 'published');
        });
    }
}
