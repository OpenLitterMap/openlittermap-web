<?php

namespace App\Console\Commands\Clusters;

use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\MapYear;
use App\Services\Clustering\ClusterJobLock;
use App\Services\Clustering\WorldClusterRollup;
use App\Services\Points\PublicMapCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class UpdateClusters extends Command
{
    protected $signature = 'clustering:update
        {--populate : Populate missing tile keys}
        {--all : Recluster all tiles}
        {--team= : Cluster a specific team by ID}
        {--all-teams : Cluster all teams with photos}
        {--stats : Show statistics only}
        {--compare-world : Audit public world clusters against photos without writing}
        {--explain : Show query execution plans}';

    protected $description = 'Update photo clustering';

    private ClusteringService $service;

    public function __construct(ClusteringService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    public function handle(): int
    {
        if ($this->option('compare-world')) {
            return $this->compareWorld();
        }

        if ($this->option('explain')) {
            $this->showQueryPlan();
            return self::SUCCESS;
        }

        $hasOption = $this->option('stats')
            || $this->option('populate')
            || $this->option('all')
            || $this->option('team')
            || $this->option('all-teams');

        if (! $hasOption) {
            $options = [
                'all'       => 'Recluster all global tiles',
                'populate'  => 'Populate missing tile keys',
                'both'      => 'Populate tile keys + recluster all',
                'team'      => 'Cluster a specific team',
                'all-teams' => 'Cluster all teams with photos',
                'stats'     => 'Show statistics only',
            ];

            $label = $this->choice('What would you like to do?', array_values($options));
            $choice = array_search($label, $options, true);

            if ($choice === 'stats') {
                $this->showStats();
                return 0;
            }

            if (in_array($choice, ['populate', 'both'])) {
                $this->populateTileKeys();
            }

            if (in_array($choice, ['all', 'both'])) {
                $this->clusterAll();
            }

            if ($choice === 'team') {
                $teamId = $this->ask('Enter team ID');
                $this->clusterTeam((int) $teamId);
            }

            if ($choice === 'all-teams') {
                $this->clusterAllTeams();
            }

            return 0;
        }

        // Show stats
        if ($this->option('stats')) {
            $this->showStats();
            return 0;
        }

        // Populate tile keys
        if ($this->option('populate')) {
            $this->populateTileKeys();
        }

        // Process clusters
        if ($this->option('all')) {
            $this->clusterAll();
        }

        // Team clustering
        if ($teamId = $this->option('team')) {
            $this->clusterTeam((int) $teamId);
        }

        if ($this->option('all-teams')) {
            $this->clusterAllTeams();
        }

        return 0;
    }

    private function populateTileKeys(): void
    {
        $this->info('Populating missing tile keys...');

        $missing = DB::table('photos')
            ->whereNull('tile_key')
            ->count();

        if ($missing === 0) {
            $this->info('All photos already have tile keys!');
            return;
        }

        $this->info("Populating $missing photos - chunking...");
        $bar = $this->output->createProgressBar($missing);
        $bar->setFormat('Tile keys  %current%/%max% [%bar%] %percent:3s%%');
        $bar->start();

        $totalTime = 0;
        while (true) {
            $start = microtime(true);
            $done = $this->service->backfillPhotoTileKeys();
            if ($done === 0) break;

            $totalTime += microtime(true) - $start;
            $bar->advance($done);
        }

        $bar->finish();
        $this->newLine();
        $this->info(sprintf('✓ tile_key back-fill complete in %.2fs', $totalTime));
    }

    private function compareWorld(): int
    {
        $start = hrtime(true);
        try {
            $levels = count(config('clustering.zoom_levels.global'));
            $result = ClusterProgress::audit($this->output, $levels, app(WorldClusterRollup::class)->compare(...));
        } catch (\Throwable $error) {
            report($error);
            $result = ['status' => 'failed', 'error' => $error::class];
        }
        $result['duration_ms'] = round((hrtime(true) - $start) / 1e6, 1);
        $clean = $result['status'] === 'clean';
        Log::log($clean ? 'info' : 'warning', 'map.world_compare', $result);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $clean ? self::SUCCESS : self::FAILURE;
    }

    private function clusterAll(): void
    {
        if (! ClusterJobLock::run(600, fn () => $this->rebuildPublic())) {
            throw new \RuntimeException('Timed out waiting for the dirty tile worker.');
        }
    }

    private function rebuildPublic(): void
    {
        $startTime = microtime(true);
        $this->info('Starting clustering process...');

        // Get zoom levels from config
        $globalZooms = config('clustering.zoom_levels.global', [0, 2, 4, 6]);
        $tileZooms = config('clustering.zoom_levels.tile', [8, 10, 12, 14, 16]);
        $levels = count($globalZooms) + count($tileZooms);
        $done = 0;

        // Global clustering for low zoom levels
        $this->info('Processing global zoom levels...');
        $globalStats = [];
        foreach ($globalZooms as $zoom) {
            $start = microtime(true);
            $count = $this->service->clusterGlobal($zoom);
            $time = microtime(true) - $start;
            $globalStats[] = compact('zoom', 'count', 'time');
            $this->line(ClusterProgress::prefix(++$done, $levels).sprintf("✓ Zoom %2d: %6d clusters (%5.2fs)", $zoom, $count, $time));
        }

        // Batch clustering for high zoom levels
        $this->info('Processing per-tile zoom levels (optimized batch mode)...');
        $tileStats = [];
        foreach ($tileZooms as $zoom) {
            $start = microtime(true);
            $memBefore = memory_get_usage(true);

            $count = $this->service->clusterAllTilesForZoom($zoom);

            $time = microtime(true) - $start;
            $memUsed = (memory_get_usage(true) - $memBefore) / 1024 / 1024;
            $tileStats[] = compact('zoom', 'count', 'time', 'memUsed');

            $this->line(ClusterProgress::prefix(++$done, $levels).sprintf(
                "✓ Zoom %2d: %6d clusters (%5.2fs, %.1fMB)",
                $zoom, $count, $time, $memUsed
            ));
        }

        $totalTime = microtime(true) - $startTime;

        if (PublicMapCache::usesClusterRevision()) {
            PublicMapCache::refreshClusters();
        } else {
            $this->flushClusterCache();
        }

        $this->newLine();
        $this->info(sprintf("✓ Clustering complete in %.2fs", $totalTime));

        // Show performance summary
        $this->showPerformanceSummary($globalStats, $tileStats, $totalTime);
    }

    private function showQueryPlan(): void
    {
        $this->info('Zoom 8 locking query plan');
        $this->line(json_encode(app(WorldClusterRollup::class)->lockingPlan(), JSON_THROW_ON_ERROR));
        if (MapYear::maintains()) {
            $this->info('Annual zoom 8 locking query plan');
            $this->line(json_encode(app(WorldClusterRollup::class)->lockingPlan(MapYear::current()), JSON_THROW_ON_ERROR));
        }
        $zoom = max(config('clustering.zoom_levels.tile'));
        $this->info("Query execution plan for all tiles at zoom $zoom");
        $this->line($this->service->explainTileQuery($zoom));

        $tile = DB::table('photos')->whereRaw(ClusteringService::ON_PUBLIC_MAP_SQL)
            ->whereNotNull('tile_key')->value('tile_key');
        if ($tile !== null) {
            $this->info("Query execution plan for tile $tile at zoom $zoom");
            $this->line($this->service->explainTileQuery($zoom, $tile));
        }
    }

    private function showPerformanceSummary(array $globalStats, array $tileStats, float $totalTime): void
    {
        $this->newLine();
        $this->info('Performance Summary:');
        $this->info('───────────────────');

        $globalTime = array_sum(array_column($globalStats, 'time'));
        $tileTime = array_sum(array_column($tileStats, 'time'));
        $globalClusters = array_sum(array_column($globalStats, 'count'));
        $tileClusters = array_sum(array_column($tileStats, 'count'));

        $this->line(sprintf("Global zooms: %.2fs for %d clusters", $globalTime, $globalClusters));
        $this->line(sprintf("Tile zooms:   %.2fs for %d clusters", $tileTime, $tileClusters));
        $this->line(sprintf("Total:        %.2fs for %d clusters", $totalTime, $globalClusters + $tileClusters));

        if ($tileTime > 0) {
            $this->line(sprintf("Throughput:   %.0f clusters/sec", $tileClusters / $tileTime));
        }
    }

    private function clusterTeam(int $teamId): void
    {
        $this->info("Clustering team $teamId...");

        $start = microtime(true);
        $count = $this->service->clusterTeam($teamId);
        $time = microtime(true) - $start;

        $this->line(sprintf("✓ Team %d: %d clusters (%.2fs)", $teamId, $count, $time));
    }

    private function clusterAllTeams(): void
    {
        $teams = DB::table('teams')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('photos')
                    ->whereColumn('photos.team_id', 'teams.id');
            })
            ->pluck('id', 'name');

        if ($teams->isEmpty()) {
            $this->info('No teams with photos found.');
            return;
        }

        $this->info(sprintf('Clustering %d teams...', $teams->count()));
        $startTime = microtime(true);
        $totalClusters = 0;
        $done = 0;

        foreach ($teams as $name => $id) {
            $start = microtime(true);
            $count = $this->service->clusterTeam($id);
            $time = microtime(true) - $start;
            $totalClusters += $count;

            $this->line(ClusterProgress::prefix(++$done, $teams->count()).sprintf("✓ %s (id=%d): %d clusters (%.2fs)", $name, $id, $count, $time));
        }

        $totalTime = microtime(true) - $startTime;
        $this->flushClusterCache();
        $this->newLine();
        $this->info(sprintf("✓ All teams complete: %d clusters in %.2fs", $totalClusters, $totalTime));
    }

    private function flushClusterCache(): void
    {
        $connection = config('cache.stores.redis.connection', 'cache');
        $prefix = config('cache.prefix', 'laravel_cache');
        $pattern = $prefix . 'clusters:v5:*';
        $redis = Redis::connection($connection);

        $keys = $redis->keys($pattern);

        if (!empty($keys)) {
            $redis->del(...$keys);
            $this->line(sprintf('✓ Flushed %d cached cluster responses', count($keys)));
        }
    }

    private function showStats(): void
    {
        $stats = $this->service->getStats();

        $this->info('Clustering Statistics:');
        $this->info('─────────────────────');

        $this->line("Total photos: " . number_format($stats['photos_total']));
        $this->line("Photos with tile keys: " . number_format($stats['photos_with_tiles']));
        $this->line("Verified photos: " . number_format($stats['photos_verified']));
        $this->line("Unique tiles: " . number_format($stats['unique_tiles']));
        $this->line("Total clusters: " . number_format($stats['clusters_total']));

        if (!empty($stats['clusters_by_zoom'])) {
            $this->newLine();
            $this->line("Clusters by zoom:");
            foreach ($stats['clusters_by_zoom'] as $zoom => $count) {
                $this->line(sprintf("  Zoom %2d: %s", $zoom, number_format($count)));
            }
        }

        // Verify data integrity
        $this->newLine();
        $this->info('Data Integrity Check:');
        $photosOnMap = $stats['photos_on_map'];
        $z16Points = DB::table('clusters')->where('zoom', 16)->where('team_id', 0)->where('year', 0)->sum('point_count');

        if ($stats['public_missing_tiles'] > 0) {
            $this->warn(sprintf('Public photos missing tile keys: %d. Run --populate before --all.', $stats['public_missing_tiles']));
        }

        if ($photosOnMap == $z16Points && $stats['public_missing_tiles'] === 0) {
            $this->line("✓ All photos on the public map accounted for in zoom 16 clusters");
        } elseif ($photosOnMap != $z16Points) {
            $this->warn(sprintf(
                "⚠ Mismatch: %d photos on the public map vs %d in zoom 16 clusters",
                $photosOnMap, $z16Points
            ));
        }
    }
}
