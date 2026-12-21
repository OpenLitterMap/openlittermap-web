<?php

namespace App\Services\Clustering;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClusteringService
{
    /**
     * Raw SQL for photos shown on the public map: public and not soft-deleted.
     */
    public const ON_PUBLIC_MAP_SQL = 'is_public = 1 AND deleted_at IS NULL';

    private const GLOBAL_CELL = ['FLOOR((lon + 180)/?)', 'FLOOR((lat + 90)/?)'];
    private const TILE_CELL = ['FLOOR(cell_x / ?)', 'FLOOR(cell_y / ?)'];

    public function clusterLevel(float $zoom): int
    {
        $levels = config('clustering.zoom_levels.all');

        return collect($levels)->first(fn ($level) => $level >= round($zoom)) ?? max($levels);
    }

    /** @return array{float, float, float, float} */
    public function bounds(array $box): array
    {
        $west = max(-180, (float) ($box['left'] ?? $box[0] ?? -180));
        $east = min(180, (float) ($box['right'] ?? $box[2] ?? 180));
        $south = (float) ($box['bottom'] ?? $box[1] ?? -90);
        $north = (float) ($box['top'] ?? $box[3] ?? 90);
        if ($south > $north) {
            [$south, $north] = [$north, $south];
        }
        return [$west, max(-90, $south), $east, min(90, $north)];
    }

    /** Use the same ordered, capped rows for the public and team maps. */
    public function visibleCells(int $level, array $bounds, int $teamId = 0, int $year = 0): Collection
    {
        [$west, $south, $east, $north] = $bounds;
        if ($west > 180 || $east < -180 || $south > $north) {
            return collect();
        }

        $limit = (int) config('clustering.max_clusters_per_request', 5000);
        $query = DB::table('clusters')->where('zoom', $level)->where('team_id', $teamId)->where('year', $year)
            ->whereBetween('lat', [$south, $north]);
        if ($west > $east) {
            $query->where(fn ($q) => $q->where('lon', '>=', $west)->orWhere('lon', '<=', $east));
        } else {
            $query->whereBetween('lon', [$west, $east]);
        }
        return $query->orderBy('lat')->orderBy('lon')->orderBy('tile_key')->orderBy('cell_x')
            ->orderBy('cell_y')->limit($limit)
            ->get(['lon', 'lat', 'point_count', 'tile_key', 'cell_x', 'cell_y']);
    }

    /**
     * Whole-degree global grids can share one index across levels. Fractional
     * grids and tile grids use the exact same divisors as the cluster writers.
     * @return array{sql: string, bindings: array, group: int, scope: string}
     */
    public function summaryGrid(int $level): array
    {
        $group = 1;
        if (in_array($level, config('clustering.zoom_levels.global'), true)) {
            [$x, $y] = self::GLOBAL_CELL;
            $size = $this->gridSizeForZoom($level);
            $whole = $size >= 1 && floor($size) === $size;
            $group = $whole ? (int) $size : 1;
            $step = $whole ? 1 : $size;
            $scope = "world:$step";
            $tile = '?';
            $bindings = [config('clustering.global_tile_key'), $step, $step];
        } else {
            [$x, $y] = self::TILE_CELL;
            $factor = $this->getCellFactor($level);
            $tile = 'tile_key';
            $bindings = [$factor, $factor];
            $scope = "tiles:$level:$factor";
        }
        $sql = "CONCAT($tile, ':', $x, ':', $y) AS cell";

        return compact('sql', 'bindings', 'group', 'scope');
    }

    /**
     * Compute tile key from coordinates
     * Handles boundary cases properly with clamping
     */
    public function computeTileKey(float $lat, float $lon): ?int
    {
        // Validate coordinates
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            return null;
        }

        // Clamp to prevent overflow (matching migration logic)
        $lat = min($lat, 89.999999);
        $lon = min($lon, 179.999999);

        // Use config for tile size
        $tileSize = config('clustering.tile_size', 0.25);
        $tileWidth = (int) (360 / $tileSize);

        // Simple formula with origin at (-90, -180)
        $latIndex = (int) floor(($lat + 90) / $tileSize);
        $lonIndex = (int) floor(($lon + 180) / $tileSize);

        return $latIndex * $tileWidth + $lonIndex;
    }

    /**
     * Get grid size for a given zoom level
     * Now uses configured grid sizes from config
     */
    private function gridSizeForZoom(int $zoom): float
    {
        // First check if we have a configured grid size for this zoom
        $configuredSize = config("clustering.grid_sizes.$zoom");
        if ($configuredSize !== null) {
            return $configuredSize;
        }

        // Fall back to calculated size
        $g = config('clustering.base_grid_deg', 90.0) / pow(2, $zoom / 2);

        // Never go smaller than the physical tile
        return max($g, config('clustering.tile_size', 0.25));
    }

    /**
     * Get minimum points required for a zoom level
     * Now uses configured value for all zoom levels
     */
    private function minPointsForZoom(int $zoom): int
    {
        // Use configured minimum cluster size (default 1 for single photo clusters)
        return config('clustering.min_cluster_size', 1);
    }

    /**
     * Get cell division factor for a zoom level
     * This converts from smallest grid cells to zoom-specific cells
     */
    private function getCellFactor(int $zoom): int
    {
        $gridSize = $this->gridSizeForZoom($zoom);
        $smallestGrid = config('clustering.smallest_grid', 0.0025);
        return max(1, (int) round($gridSize / $smallestGrid));
    }

    /**
     * Fill tile_key for the next N un-processed photos
     */
    public function backfillPhotoTileKeys(int $chunk = 50000): int
    {
        $chunk = config('clustering.update_chunk_size', $chunk);

        // Grab the highest id that still needs a key
        $max = DB::table('photos')
            ->whereNull('tile_key')
            ->whereBetween('lat', [-90, 90])
            ->whereBetween('lon', [-180, 180])
            ->orderBy('id')
            ->limit($chunk)
            ->max('id');

        if (!$max) {
            return 0;
        }

        $tileSize = config('clustering.tile_size', 0.25);
        $tileWidth = (int)(360 / $tileSize);

        // One set-based UPDATE - no insert, uses MySQL maths only
        return DB::affectingStatement("
            UPDATE photos
            SET tile_key =
                FLOOR((lat + 90) / {$tileSize}) * {$tileWidth} +
                FLOOR((lon + 180) / {$tileSize})
            WHERE id <= ?
              AND tile_key IS NULL
              AND lat BETWEEN -90 AND 90
              AND lon BETWEEN -180 AND 180
        ", [$max]);
    }

    /** Direct photo reference shared by the nightly rebuild and the independent audit. */
    public function globalQuery(int $zoom, int $year = 0): array
    {
        [$x, $y] = self::GLOBAL_CELL;
        $grid = $this->gridSizeForZoom($zoom);

        $range = $year ? ' AND datetime >= ? AND datetime < ?' : '';
        $dates = $year ? MapYear::range($year) : [];

        return ["
            SELECT ? AS tile_key, ? AS zoom, ? AS year, cell_x, cell_y,
                   AVG(lat) AS lat, AVG(lon) AS lon, COUNT(*) AS point_count, ? AS grid_size
            FROM (
                SELECT lat, lon, {$x} AS cell_x, {$y} AS cell_y
                FROM photos WHERE ".self::ON_PUBLIC_MAP_SQL.$range."
            ) AS grouped_photos
            GROUP BY cell_x, cell_y
            HAVING COUNT(*) >= ?
        ", [config('clustering.global_tile_key'), $zoom, $year, $grid, $grid, $grid, ...$dates, $this->minPointsForZoom($zoom)]];
    }

    public function clusterGlobal(int $zoom): int
    {
        return DB::transaction(function () use ($zoom) {
            DB::table('clusters')->where('team_id', 0)->where('year', 0)
                ->where('tile_key', config('clustering.global_tile_key'))->where('zoom', $zoom)->delete();

            return $this->insertClusters($this->globalQuery($zoom));
        }, 3);
    }

    /** @param array{string, array} $query SELECT and bindings from globalQuery(), tileQuery() or yearQuery() */
    public function insertClusters(array $query): int
    {
        [$sql, $bindings] = $query;

        return DB::affectingStatement(
            'INSERT INTO clusters (tile_key, zoom, year, cell_x, cell_y, lat, lon, point_count, grid_size) '.$sql,
            $bindings
        );
    }

    /**
     * Cluster all tiles for deep zoom levels - OPTIMIZED VERSION
     * Uses generated columns for massive performance improvement
     */
    public function clusterAllTilesForZoom(int $zoom): int
    {
        // Check if generated columns exist
        if (!Schema::hasColumn('photos', 'cell_x') || !Schema::hasColumn('photos', 'cell_y')) {
            throw new \RuntimeException('Generated columns cell_x and cell_y are required. Run migrations first.');
        }

        $globalTileKey = config('clustering.global_tile_key');

        DB::transaction(function () use ($zoom, $globalTileKey) {
            // Delete existing global tile clusters for this zoom (team_id=0, exclude global sentinel)
            DB::table('clusters')
                ->where('zoom', $zoom)
                ->where('team_id', 0)->where('year', 0)
                ->where('tile_key', '!=', $globalTileKey)
                ->delete();

            $this->insertClusters($this->tileQuery($zoom, null));
        }, 3);

        return DB::table('clusters')
            ->where('zoom', $zoom)
            ->where('tile_key', '!=', $globalTileKey)
            ->where('team_id', 0)->where('year', 0)->count();
    }

    /**
     * EXPERIMENTAL: Hierarchical clustering using previous zoom results
     * This is even faster for deep zooms but requires careful testing
     */
    public function clusterHierarchical(int $fromZoom, int $toZoom): int
    {
        $min = $this->minPointsForZoom($toZoom);
        $fromGrid = $this->gridSizeForZoom($fromZoom);
        $toGrid = $this->gridSizeForZoom($toZoom);
        $gridRatio = $fromGrid / $toGrid;

        // Create temporary table from previous zoom
        DB::statement("
            CREATE TEMPORARY TABLE tmp_clusters_z{$fromZoom} AS
            SELECT * FROM clusters WHERE team_id = 0 AND year = 0 AND zoom = ?
        ", [$fromZoom]);

        // Delete existing clusters for target zoom
        DB::table('clusters')->where('team_id', 0)->where('year', 0)->where('zoom', $toZoom)->delete();

        // Generate new clusters from previous zoom
        DB::statement("
            INSERT INTO clusters
              (tile_key, zoom, year, cell_x, cell_y,
               lat, lon, point_count)
            SELECT
              tile_key, ?, 0,
              FLOOR(cell_x * ?),
              FLOOR(cell_y * ?),
              AVG(lat), AVG(lon),
              SUM(point_count)
            FROM tmp_clusters_z{$fromZoom}
            GROUP BY tile_key,
                     FLOOR(cell_x * ?),
                     FLOOR(cell_y * ?)
            HAVING SUM(point_count) >= ?
        ", [$toZoom, $gridRatio, $gridRatio, $gridRatio, $gridRatio, $min]);

        // Drop temporary table
        DB::statement("DROP TEMPORARY TABLE tmp_clusters_z{$fromZoom}");

        return DB::table('clusters')->where('team_id', 0)->where('year', 0)->where('zoom', $toZoom)->count();
    }

    /**
     * Mark a tile as dirty with optional backoff
     */
    public function markTileDirty(int $tileKey, bool $withBackoff = false): void
    {
        if (! $withBackoff) {
            $this->markTilesDirty([$tileKey]);
            return;
        }

        // Only a failed clustering attempt advances backoff.
        DB::statement('
            INSERT INTO dirty_tiles (tile_key, changed_at, attempts)
            VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE
                changed_at = DATE_ADD(VALUES(changed_at), INTERVAL LEAST(29, attempts * 5) MINUTE),
                attempts = LEAST(255, attempts + 1)
        ', [$tileKey, now()->addMinute()]);
    }

    /** @param list<int> $tileKeys */
    public function markTilesDirty(array $tileKeys): void
    {
        if (! $tileKeys) {
            return;
        }
        sort($tileKeys, SORT_NUMERIC);
        $now = now();
        DB::table('dirty_tiles')->upsert(array_map(fn ($key) => [
            'tile_key' => $key, 'changed_at' => $now, 'attempts' => 0,
        ], array_unique($tileKeys)), ['tile_key'], ['changed_at']);
    }

    /**
     * Get clustering statistics
     */
    public function getStats(): array
    {
        return [
            'photos_total' => DB::table('photos')->count(),
            'photos_with_tiles' => DB::table('photos')->whereNotNull('tile_key')->count(),
            'photos_verified' => DB::table('photos')->where('verified', '>=', 2)->count(),
            'photos_on_map' => DB::table('photos')
                ->whereRaw(self::ON_PUBLIC_MAP_SQL)
                ->count(),
            'public_missing_tiles' => DB::table('photos')
                ->whereRaw(self::ON_PUBLIC_MAP_SQL)
                ->whereNull('tile_key')
                ->count(),
            'unique_tiles' => DB::table('photos')
                ->whereNotNull('tile_key')
                ->whereRaw(self::ON_PUBLIC_MAP_SQL)
                ->distinct('tile_key')
                ->count('tile_key'),
            'clusters_total' => DB::table('clusters')->where('year', 0)->count(),
            'clusters_by_zoom' => DB::table('clusters')->where('year', 0)
                ->select('zoom', DB::raw('COUNT(*) as count'))
                ->groupBy('zoom')
                ->pluck('count', 'zoom')
                ->toArray(),
        ];
    }

    /**
     * Debug clustering for a specific tile
     */
    public function debugClustering(int $tileKey): array
    {
        $photos = DB::table('photos')
            ->where('tile_key', $tileKey)
            ->whereRaw(self::ON_PUBLIC_MAP_SQL)
            ->count();

        $clusters = DB::table('clusters')->where('team_id', 0)->where('year', 0)
            ->where('tile_key', $tileKey)
            ->get();

        return [
            'tile_key' => $tileKey,
            'photo_count' => $photos,
            'cluster_count' => $clusters->count(),
            'clusters_by_zoom' => $clusters->groupBy('zoom')->map->count(),
            'total_points_in_clusters' => $clusters->sum('point_count'),
        ];
    }

    /**
     * Cluster all photos for a specific team across all zoom levels
     *
     * @return int Total clusters created
     */
    public function clusterTeam(int $teamId): int
    {
        $globalZooms = config('clustering.zoom_levels.global', [0, 2, 4, 6]);
        $tileZooms = config('clustering.zoom_levels.tile', [8, 10, 12, 14, 16]);
        $globalTileKey = config('clustering.global_tile_key');
        $min = $this->minPointsForZoom(0);
        $totalClusters = 0;

        // Delete existing clusters for this team
        DB::table('clusters')->where('team_id', $teamId)->delete();

        [$xSql, $ySql] = self::GLOBAL_CELL;
        // Global zoom levels — compute cells from lat/lon
        foreach ($globalZooms as $zoom) {
            $g = $this->gridSizeForZoom($zoom);

            DB::statement("
                INSERT INTO clusters
                  (team_id, tile_key, zoom, year, cell_x, cell_y,
                   lat, lon, point_count, grid_size)
                SELECT
                  ?, ? AS tile_key, ?, 0,
                  cell_x, cell_y,
                  AVG(lat), AVG(lon),
                  COUNT(*),
                  ?
                FROM (
                  SELECT
                    lat, lon,
                    {$xSql} AS cell_x,
                    {$ySql} AS cell_y
                  FROM photos
                  WHERE team_id = ?
                    AND verified >= 1
                    AND is_public = 1
                    AND lat BETWEEN -90 AND 90
                    AND lon BETWEEN -180 AND 180
                ) AS grouped_photos
                GROUP BY cell_x, cell_y
                HAVING COUNT(*) >= ?
            ", [$teamId, $globalTileKey, $zoom, $g, $g, $g, $teamId, $min]);

            $totalClusters += DB::table('clusters')
                ->where('team_id', $teamId)
                ->where('zoom', $zoom)
                ->count();
        }

        [$xSql, $ySql] = self::TILE_CELL;
        // Tile zoom levels — use generated cell columns
        foreach ($tileZooms as $zoom) {
            $factor = $this->getCellFactor($zoom);
            $gridSize = $this->gridSizeForZoom($zoom);

            DB::statement("
                INSERT INTO clusters
                  (team_id, tile_key, zoom, year, cell_x, cell_y,
                   lat, lon, point_count, grid_size)
                SELECT
                  ?, tile_key, ?, 0,
                  cluster_x, cluster_y,
                  AVG(lat), AVG(lon),
                  COUNT(*),
                  ?
                FROM (
                  SELECT
                    tile_key, lat, lon,
                    {$xSql} AS cluster_x,
                    {$ySql} AS cluster_y
                  FROM photos
                  WHERE team_id = ?
                    AND verified >= 1
                    AND is_public = 1
                    AND tile_key IS NOT NULL
                ) AS grouped_photos
                GROUP BY tile_key, cluster_x, cluster_y
                HAVING COUNT(*) >= ?
            ", [$teamId, $zoom, $gridSize, $factor, $factor, $teamId, $min]);

            $totalClusters += DB::table('clusters')
                ->where('team_id', $teamId)
                ->where('zoom', $zoom)
                ->count();
        }

        return $totalClusters;
    }

    /**
     * Cluster a specific tile across all zoom levels
     */
    public function clusterTile(int $tileKey): void
    {
        $globalTileKey = config('clustering.global_tile_key');

        // Skip if this is the global tile key
        if ($tileKey == $globalTileKey) {
            return;
        }

        // Get all configured zoom levels
        $tileZooms = config('clustering.zoom_levels.tile', [8, 10, 12, 14, 16]);

        DB::transaction(function () use ($tileKey, $tileZooms) {
            // Replace every represented year, including years whose last photo just left.
            DB::table('clusters')->where('team_id', 0)->where('tile_key', $tileKey)
                ->whereIn('zoom', $tileZooms)
                ->when(! MapYear::maintains(), fn ($q) => $q->where('year', 0))
                ->delete();

            foreach ($tileZooms as $zoom) {
                $this->insertClusters($this->tileQuery($zoom, $tileKey));
                if (MapYear::maintains()) {
                    $years = MapYear::range(MapYear::FIRST, MapYear::current());
                    $this->insertClusters($this->tileQuery($zoom, $tileKey, $years));
                }
            }
        }, 3);
    }

    /**
     * The same aggregation is used by incremental work, rebuilds and EXPLAIN.
     *
     * @param array{string, string}|null $dates Group by capture year within this range. Null means all time.
     */
    private function tileQuery(int $zoom, ?int $tileKey, ?array $dates = null): array
    {
        [$xSql, $ySql] = self::TILE_CELL;
        $factor = $this->getCellFactor($zoom);
        $where = self::ON_PUBLIC_MAP_SQL . ($tileKey === null ? ' AND tile_key IS NOT NULL' : ' AND tile_key = ?');
        $bindings = [$zoom, $this->gridSizeForZoom($zoom), $factor, $factor];
        if ($tileKey !== null) {
            $bindings[] = $tileKey;
        }
        $capture = '0';
        if ($dates) {
            $capture = 'YEAR(datetime)';
            $where .= ' AND datetime >= ? AND datetime < ?';
            array_push($bindings, ...$dates);
        }
        $bindings[] = $this->minPointsForZoom($zoom);

        return ["
            SELECT tile_key, ? AS zoom, capture_year AS year, cluster_x AS cell_x, cluster_y AS cell_y,
                   AVG(lat) AS lat, AVG(lon) AS lon, COUNT(*) AS point_count, ? AS grid_size
            FROM (
                SELECT tile_key, lat, lon, {$capture} AS capture_year, {$xSql} AS cluster_x, {$ySql} AS cluster_y
                FROM photos WHERE {$where}
            ) AS grouped_photos
            GROUP BY tile_key, capture_year, cluster_x, cluster_y
            HAVING COUNT(*) >= ?
        ", $bindings];
    }

    /** Direct photo reference for a bounded year, independent of stored clusters. */
    public function yearQuery(int $zoom, int $year): array
    {
        return in_array($zoom, config('clustering.zoom_levels.global'), true)
            ? $this->globalQuery($zoom, $year)
            : $this->tileQuery($zoom, null, MapYear::range($year));
    }

    public function explainTileQuery(int $zoom, ?int $tileKey = null): string
    {
        [$sql, $bindings] = $this->tileQuery($zoom, $tileKey);

        return DB::selectOne('EXPLAIN FORMAT=JSON ' . $sql, $bindings)->EXPLAIN;
    }

    /**
     * Rebuild affected public aggregates before a withdrawal becomes cacheable.
     * A recent upload may never have been clustered, so subtracting one from a
     * stored count or centroid would corrupt the other photos in the cell.
     */
    public function refreshWithdrawnLocations(iterable $locations): void
    {
        $tiles = $cells = [];
        foreach ($locations as $location) {
            if (isset($location['tile_key'])) {
                $tiles[$location['tile_key']] = true;
            }
            if (! isset($location['lat'], $location['lon'])) {
                continue;
            }
            $year = (int) substr((string) ($location['datetime'] ?? ''), 0, 4);
            $years = MapYear::maintains() && $year >= MapYear::FIRST && $year <= MapYear::current() ? [0, $year] : [0];
            foreach (config('clustering.zoom_levels.global') as $zoom) {
                $grid = $this->gridSizeForZoom($zoom);
                $x = (int) floor(($location['lon'] + 180) / $grid);
                $y = (int) floor(($location['lat'] + 90) / $grid);
                foreach ($years as $clusterYear) {
                    $cells[$clusterYear][$zoom]["$x,$y"] = [$x, $y];
                }
            }
        }

        $global = config('clustering.global_tile_key');
        DB::transaction(function () use ($tiles, $cells, $global) {
            // Lock physical rows first. A publisher may be creating the first world
            // level while we wait, so discover current levels only after tile repair.
            // The primary key starts with (team_id, tile_key). A team/zoom scan can
            // also lock the gap for a new world row while waiting for the tile.
            $existing = DB::table('clusters')->forceIndex('PRIMARY')->where('team_id', 0)
                ->when(! MapYear::maintains(), fn ($q) => $q->where('year', 0))
                ->whereIn('tile_key', array_keys($tiles))->orderBy('tile_key')
                ->lockForUpdate()->pluck('tile_key')->unique();

            foreach ($existing as $tile) {
                $this->clusterTile($tile);
            }

            // All time (0) first, then ascending years, so concurrent repairs lock in one order.
            ksort($cells);
            foreach ($cells as $year => $affected) {
                $levels = DB::table('clusters')->where('team_id', 0)->where('year', $year)
                    ->where('tile_key', $global)->orderBy('zoom')->lockForUpdate()->pluck('zoom')->unique();
                foreach ($levels as $zoom) {
                    if (isset($affected[$zoom])) {
                        $this->refreshGlobalCells($zoom, array_values($affected[$zoom]), $year);
                    }
                }
            }
        }, 3);
    }

    /** @param list<array{int, int}> $cells */
    private function refreshGlobalCells(int $zoom, array $cells, int $year): void
    {
        [$xSql, $ySql] = self::GLOBAL_CELL;
        $global = config('clustering.global_tile_key');
        $grid = $this->gridSizeForZoom($zoom);
        $pairs = implode(',', array_fill(0, count($cells), '(?, ?)'));
        $bindings = array_merge(...$cells);

        // Bound the covering index scan before applying the exact grid predicate.
        $xs = array_column($cells, 0);
        $ys = array_column($cells, 1);
        $bounds = [
            min($xs) * $grid - 180, (max($xs) + 1) * $grid - 180,
            min($ys) * $grid - 90, (max($ys) + 1) * $grid - 90,
        ];

        DB::table('clusters')->where('team_id', 0)->where('tile_key', $global)
            ->where('zoom', $zoom)->where('year', $year)
            ->whereRaw("(cell_x, cell_y) IN ($pairs)", $bindings)->delete();
        $range = $year ? ' AND datetime >= ? AND datetime < ?' : '';
        $dates = $year ? MapYear::range($year) : [];
        DB::statement("
            INSERT INTO clusters (tile_key, zoom, year, cell_x, cell_y, lat, lon, point_count, grid_size)
            SELECT ?, ?, ?, x, y, AVG(lat), AVG(lon), COUNT(*), ?
            FROM (
                SELECT lat, lon, {$xSql} AS x, {$ySql} AS y
                FROM photos WHERE " . self::ON_PUBLIC_MAP_SQL . "
                  AND lon BETWEEN ? AND ? AND lat BETWEEN ? AND ? {$range}
            ) AS source
            WHERE (x, y) IN ($pairs)
            GROUP BY x, y HAVING COUNT(*) >= ?
        ", [$global, $zoom, $year, $grid, $grid, $grid, ...$bounds, ...$dates, ...$bindings, $this->minPointsForZoom($zoom)]);
    }
}
