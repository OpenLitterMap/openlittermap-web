<?php

namespace App\Console\Commands\Clusters;

use App\Services\Clustering\MapYear;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\ClusterJobLock;
use App\Services\Clustering\WorldClusterRollup;
use App\Services\Points\PublicMapCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProcessDirtyTiles extends Command
{
    protected $signature = 'clustering:process-dirty
        {--limit=100 : Maximum number of tiles to process}';

    protected $description = 'Process tiles marked as dirty';

    private const FAILURE_ALERT = 'map:clusters:failed-tiles';

    public function handle(ClusteringService $service, WorldClusterRollup $rollup): int
    {
        $status = self::SUCCESS;
        $ran = ClusterJobLock::run(0, function () use ($service, $rollup, &$status) {
            $status = $this->processDirtyTiles($service, $rollup);
        });
        if (! $ran) {
            $this->info('Another public cluster job is running. Retrying next tick.');
        }

        return $status;
    }

    private function processDirtyTiles(ClusteringService $service, WorldClusterRollup $rollup): int
    {
        $tiles = DB::table('dirty_tiles')->where('changed_at', '<=', now())
            ->orderBy('changed_at')->orderBy('tile_key')
            ->limit(max(1, (int) $this->option('limit')))->pluck('tile_key');
        $processed = 0;
        $failed = 0;
        $published = false;
        $enabled = PublicMapCache::usesClusterRevision();

        $bar = ClusterProgress::bar($this->output, $tiles->count(), 'Dirty tiles', liveOnly: true);
        try {
            foreach ($tiles as $tileKey) {
                try {
                    $processed += DB::transaction(function () use ($service, $tileKey) {
                        $dirty = DB::table('dirty_tiles')->where('tile_key', $tileKey)
                            ->where('changed_at', '<=', now());
                        if (! $dirty->lockForUpdate()->first()) {
                            return 0;
                        }

                        $service->clusterTile($tileKey);
                        $dirty->delete();

                        return 1;
                    }, 3);
                } catch (Throwable $error) {
                    $bar?->clear();
                    $failed++;
                    report($error);
                    $service->markTileDirty($tileKey, true);
                    $this->error('Tile rebuild failed. Retrying with backoff. '.$error::class);
                }
                $bar?->advance();
            }

            ClusterProgress::finish($this->output, $bar);
            $this->info("Tiles processed: $processed, failed: $failed");
            if ($enabled) {
                if (DB::table('dirty_tiles')->where('attempts', '>', 0)->exists()) {
                    $message = 'Incremental world publication paused until failed tiles are repaired.';
                    $this->warn($message);
                    if (Cache::add(self::FAILURE_ALERT, true, 86400)) {
                        report(new RuntimeException($message));
                    }

                    return self::FAILURE;
                }

                if ($processed) {
                    Cache::forget(self::FAILURE_ALERT);
                }

                // Even an empty queue can follow a crash after the last tile committed.
                if (config('clustering.world_rollup')) {
                    $published = $rollup->publish();
                    $this->info($published ? 'Published world clusters.' : 'World clusters unchanged.');
                }
                if (MapYear::maintains()) {
                    // Include empty years so the last stale cell can disappear after a crash.
                    $years = range(MapYear::FIRST, MapYear::current());
                    $bar = ClusterProgress::bar($this->output, count($years), 'Annual world levels', liveOnly: true);
                    foreach ($years as $year) {
                        $published = $rollup->publish($year) || $published;
                        $bar?->advance();
                    }
                    ClusterProgress::finish($this->output, $bar);
                }
            }
        } finally {
            // Regional geometry can change without altering a single world centre.
            if ($enabled && ($processed || $published)) {
                DB::afterCommit(function () {
                    try {
                        PublicMapCache::refreshClusters();
                    } catch (Throwable $error) {
                        report($error);
                        $this->warn('Cluster cache refresh failed. Existing responses will expire.');
                    }
                });
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
