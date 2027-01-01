<?php

namespace App\Services\Clustering;

use App\Services\Points\PublicMapCache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class AnnualClusters
{
    public function __construct(private ClusteringService $grid) {}

    /** Check the requested range before replacing the first year of a backfill. */
    public function missingTileYear(int $first, int $last): ?int
    {
        [$start, $end] = MapYear::range($first, $last);
        $date = DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL)
            ->whereNull('tile_key')
            ->where('datetime', '>=', $start)
            ->where('datetime', '<', $end)
            ->min('datetime');

        return $date === null ? null : (int) substr($date, 0, 4);
    }

    /** Caller holds the public job lock. Commit one complete year at a time. */
    public function rebuild(int $year, ?\Closure $beforeZoom = null): void
    {
        DB::transaction(function () use ($year, $beforeZoom): void {
            if ($this->missingTileYear($year, $year) !== null) {
                throw new RuntimeException("Missing tile keys for $year. Run clustering:update --populate first.");
            }

            // Match withdrawal lock order. Never consume a concurrent upload's dirty marker.
            $done = 0;
            foreach (['tile', 'global'] as $scope) {
                foreach (config("clustering.zoom_levels.$scope") as $zoom) {
                    $beforeZoom?->__invoke($done++, $zoom);
                    DB::table('clusters')->where('team_id', 0)->where('year', $year)->where('zoom', $zoom)->delete();
                    $this->grid->insertClusters($this->grid->yearQuery($zoom, $year));
                }
            }

            DB::afterCommit(fn () => PublicMapCache::refreshClusters());
        }, 3);
    }

    /** Compare uncapped physical and world cells on a single snapshot, without writing. */
    public function compare(array $years, ?\Closure $beforeZoom = null): array
    {
        return DB::transaction(function () use ($years, $beforeZoom) {
            $excluded = DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL)
                ->whereRaw('(datetime IS NULL OR datetime < ? OR datetime >= ?)', MapYear::range(MapYear::FIRST, MapYear::current()))->count();
            $queue = DB::table('dirty_tiles')->selectRaw('COUNT(*) pending, COUNT(IF(attempts > 0,1,NULL)) failed')->first();
            $errors = [];
            $totals = [];
            $done = 0;
            foreach ($years as $year) {
                $photos = DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL);
                MapYear::filter($photos, $year);
                $totals[$year] = $photos->count();
                $tile = config('clustering.tile_size');
                $invalid = $photos->whereRaw('(tile_key IS NULL OR lat IS NULL OR lon IS NULL
                    OR lat NOT BETWEEN -90 AND 90 OR lon NOT BETWEEN -180 AND 180 OR lat = 90 OR lon = 180
                    OR tile_key <> FLOOR((lat + 90) / ?) * ? + FLOOR((lon + 180) / ?))',
                    [$tile, (int) (360 / $tile), $tile])->count();
                if ($invalid) {
                    $errors[$year]['invalid_locations'] = $invalid;
                }

                foreach (config('clustering.zoom_levels.all') as $zoom) {
                    $beforeZoom?->__invoke($done++, $zoom, $year);
                    [$sql, $bindings] = $this->grid->yearQuery($zoom, $year);
                    // Match by physical tile as well as cell. Adjacent tiles can share cell indices.
                    $diff = DB::selectOne("WITH expected AS ($sql),
                        actual AS (SELECT * FROM clusters WHERE team_id = 0 AND year = ? AND zoom = ?)
                        SELECT COUNT(IF(a.tile_key IS NULL, 1, NULL)) AS missing,
                            COUNT(IF(a.point_count <> e.point_count OR a.grid_size <> e.grid_size
                                OR ABS(a.lat - e.lat) > 1e-7 OR ABS(a.lon - e.lon) > 1e-7, 1, NULL)) AS changed,
                            (SELECT COUNT(*) FROM actual a LEFT JOIN expected e USING (tile_key, cell_x, cell_y)
                                WHERE e.tile_key IS NULL) AS extra
                        FROM expected e LEFT JOIN actual a USING (tile_key, cell_x, cell_y)",
                        [...$bindings, $year, $zoom]);
                    if ($diff->missing || $diff->changed || $diff->extra) {
                        $errors[$year][$zoom] = $diff;
                    }
                }
            }

            $status = $errors || $queue->failed ? 'failed' : ($queue->pending ? 'backlog' : 'clean');
            return compact('status', 'totals', 'excluded', 'queue', 'errors');
        });
    }
}
