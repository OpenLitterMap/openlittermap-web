<?php

namespace Tests\Feature\Map\Clusters;

use App\Models\Photo;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\WorldClusterRollup;
use App\Services\Points\PublicMapCache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Laravel\Features\ConsoleSchedulingIntegration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Tests\TestCase;

class WorldClusterRollupTest extends TestCase
{
    private ClusteringService $grid;
    private WorldClusterRollup $rollup;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clustering.world_rollup' => true]);
        $this->grid = app(ClusteringService::class);
        $this->rollup = app(WorldClusterRollup::class);
    }

    private function photo(float $lat = 52.1, float $lon = -8.1, array $extra = []): Photo
    {
        return Photo::factory()->create($extra + [
            'is_public' => true, 'verified' => 0, 'datetime' => '2022-05-01', 'lat' => $lat, 'lon' => $lon,
        ]);
    }

    public function test_worker_recovers_an_empty_queue_and_agrees_with_direct_photos_at_every_level(): void
    {
        config(['clustering.world_rollup' => false, 'clustering.max_clusters_per_request' => 1]);
        $this->photo();
        $this->photo();
        $this->photo(52.4, -8.1);
        $this->photo(-40, -179.99);
        $this->photo(-40, 179.99);
        $this->photo(0, 0, ['is_public' => false]);
        $this->photo(0, 0, ['deleted_at' => now()]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseCount('dirty_tiles', 0);
        $this->assertDatabaseMissing('clusters', ['zoom' => 6, 'year' => 0]);

        config(['clustering.world_rollup' => true]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertSame('clean', $this->rollup->compare()['status']);
        $this->artisan('clustering:update --compare-world')->assertSuccessful();
        foreach ([0, 2, 4, 6] as $zoom) {
            $this->assertEquals(5, DB::table('clusters')->where('year', 0)->where('zoom', $zoom)->sum('point_count'));
        }
        $this->assertEqualsWithDelta(52.2, DB::table('clusters')->where('year', 0)->where('zoom', 6)->where('point_count', 3)->value('lat'), 1e-7);

        $revision = PublicMapCache::clusterVersion();
        DB::enableQueryLog();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/for share|lock in share mode|^(delete|insert|update)/i', $query['query']);
        }
        $this->assertSame($revision, PublicMapCache::clusterVersion());
    }

    public function test_audit_is_read_only_and_reports_backlog_missing_keys_and_edge_photos(): void
    {
        $this->photo();
        $this->assertSame('backlog', $this->rollup->compare()['status']);
        $this->artisan('clustering:update --compare-world --all')->assertFailed();
        $this->assertDatabaseCount('clusters', 0);
        $this->photo(90, 0);
        $this->photo(0, 180);
        DB::table('photos')->where('lat', 52.1)->update(['tile_key' => null]);
        $report = $this->rollup->compare();
        $this->assertSame('failed', $report['status']);
        foreach (['north_edge', 'east_edge', 'missing_keys'] as $key) {
            $this->assertEquals(1, $report['coverage'][$key]);
        }
    }

    public static function exactEdges(): array
    {
        return [
            'north' => [90.0, 0.1, 89.99, 0.1, 'north_edge'],
            'east' => [0.1, 180.0, 0.1, 179.99, 'east_edge'],
        ];
    }

    #[DataProvider('exactEdges')]
    public function test_zoom_eight_keeps_an_exact_edge_separate_from_its_neighbour(
        float $lat, float $lon, float $nearLat, float $nearLon, string $count
    ): void {
        $edge = $this->photo($lat, $lon);
        $neighbour = $this->photo($nearLat, $nearLon);
        $this->assertSame($edge->tile_key, $neighbour->tile_key);
        $this->grid->clusterTile($edge->tile_key);
        $this->assertSame(2, DB::table('clusters')->where('year', 0)->where('zoom', 8)->count());
        $this->assertEquals(1, $this->rollup->compare()['coverage'][$count]);
        $this->expectExceptionMessage('Exact north or east edge');
        $this->rollup->publish();
    }

    public function test_equal_totals_cannot_hide_moved_centres_or_missing_and_extra_cells(): void
    {
        $this->photo();
        $this->photo(11, 12);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        DB::table('clusters')->where('year', 0)->where('zoom', 6)->where('lat', '>', 50)->update(['cell_x' => 900]);
        DB::table('clusters')->where('year', 0)->where('zoom', 4)->where('lat', '<', 50)->increment('lat', 0.1);
        $report = $this->rollup->compare();
        $this->assertSame('failed', $report['status']);
        $this->assertSame(1, $report['published'][6]['missing']);
        $this->assertSame(1, $report['published'][6]['extra']);
        $this->assertSame(1, $report['published'][4]['changed']);
        $this->assertTrue($this->rollup->publish());
        $this->assertSame('clean', $this->rollup->compare()['status']);
    }

    public function test_publication_preserves_team_and_year_rows_and_rolls_back_failed_replacement(): void
    {
        $this->photo();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        foreach ([8, 6] as $level) {
            $row = (array) DB::table('clusters')->where('year', 0)->where('zoom', $level)->first();
            unset($row['location']);
            DB::table('clusters')->insert(['team_id' => 5] + $row);
            DB::table('clusters')->insert(['year' => 2021] + $row);
        }
        $this->photo();
        $this->grid->clusterAllTilesForZoom(8);
        $armed = true;
        DB::listen(static function ($event) use (&$armed) {
            if ($armed && str_starts_with($event->sql, 'delete from ')) {
                $armed = false;
                throw new RuntimeException('interrupted');
            }
        });
        try {
            $this->rollup->publish();
            $this->fail('Expected publication failure');
        } catch (RuntimeException $error) {
            $this->assertSame('interrupted', $error->getMessage());
        }
        $this->assertEquals(4, DB::table('clusters')->where('zoom', '<', 8)->where('team_id', 0)->where('year', 0)->sum('point_count'));
        $this->assertTrue($this->rollup->publish());
        $this->assertEquals(2, DB::table('clusters')->where('team_id', 5)->count());
        $this->assertEquals(2, DB::table('clusters')->where('year', 2021)->count());
        $this->assertCount(1, $this->grid->visibleCells(6, [-180, -90, 180, 90]));
    }

    public function test_failed_tile_defers_the_world_but_committed_regional_work_expires_its_cache(): void
    {
        $photo = $this->photo();
        $this->grid->markTileDirty($photo->tile_key, true);
        $this->photo(20, 20);
        $version = PublicMapCache::clusterVersion();
        $this->artisan('clustering:process-dirty')->assertFailed();
        $this->assertNotSame($version, PublicMapCache::clusterVersion());
        $this->assertDatabaseHas('clusters', ['zoom' => 8]);
        $this->assertDatabaseMissing('clusters', ['zoom' => 6, 'year' => 0]);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key, 'attempts' => 1]);
        DB::table('dirty_tiles')->update(['attempts' => 255, 'changed_at' => now()->subDays(2)]);
        $this->grid->markTileDirty($photo->tile_key, true);
        $this->grid->markTileDirty($photo->tile_key);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key, 'attempts' => 255]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertSame('clean', $this->rollup->compare()['status']);
    }

    public function test_world_and_regional_cache_refresh_without_evicting_points_even_for_equal_parent(): void
    {
        $photo = $this->photo();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $privacy = PublicMapCache::version();
        $summary = '/api/map/summary?'.http_build_query(['zoom' => 6, 'bbox' => [
            'left' => -10, 'right' => -7, 'bottom' => 50, 'top' => 53,
        ]]);
        $this->getJson($summary)->assertOk()->assertJsonPath('photos', 1);
        $url = '/api/clusters?zoom=6';
        $etag = $this->getJson($url)->assertOk()->headers->get('ETag');
        $this->photo();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->getJson($url, ['If-None-Match' => $etag])->assertOk()->assertJsonPath('features.0.properties.point_count', 2);
        $this->getJson($summary)->assertOk()->assertJsonPath('photos', 2);
        $revision = PublicMapCache::clusterVersion();
        $this->getJson('/api/clusters?zoom=16')->assertJsonCount(1, 'features');

        DB::table('photos')->where('id', $photo->id)->update(['lat' => 52.08]);
        DB::table('photos')->where('id', '!=', $photo->id)->update(['lat' => 52.12]);
        $this->grid->markTileDirty($photo->tile_key);
        $this->artisan('clustering:process-dirty')->expectsOutput('World clusters unchanged.')->assertSuccessful();
        $this->assertNotSame($revision, PublicMapCache::clusterVersion());
        $this->getJson('/api/clusters?zoom=16')->assertJsonCount(2, 'features');
        $this->assertSame($privacy, PublicMapCache::version());
    }

    public function test_empty_or_misaligned_sources_cannot_wipe_a_populated_world(): void
    {
        $this->photo();
        $this->grid->clusterGlobal(6);
        try {
            $this->rollup->publish();
            $this->fail('Missing source accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('empty zoom 8', $error->getMessage());
        }
        $this->assertDatabaseHas('clusters', ['zoom' => 6, 'year' => 0]);
        config(['clustering.grid_sizes.6' => 2.1]);
        $this->expectExceptionMessage('does not align');
        $this->rollup->publish();
    }

    public function test_comparison_is_scheduled_only_when_enabled_before_the_nightly_rebuild(): void
    {
        foreach ([false, true] as $enabled) {
            config(['clustering.world_rollup' => $enabled]);
            $events = collect(app(Kernel::class)->resolveConsoleSchedule()->events())
                ->filter(fn ($event) => str_contains($event->command ?? '', 'clustering:'))
                ->reject(fn ($event) => str_contains($event->command, 'clustering:year'))->values();
            $this->assertCount($enabled ? 3 : 2, $events);
            foreach ($events as $event) {
                $this->assertFalse($event->runInBackground);
            }
            $this->assertStringContainsString('clustering:process-dirty', $events->first()->command);
            if ($enabled) {
                $this->assertStringContainsString('--compare-world', $events[1]->command);
                $this->assertSame('10 0 * * *', $events[1]->expression);
            }
            $this->assertStringContainsString('--all --all-teams', $events->last()->command);
            $this->assertSame('10 0 * * *', $events->last()->expression);
        }
    }

    public function test_default_batch_limit_retains_the_backlog_and_drains_on_the_next_run(): void
    {
        $photo = $this->photo();
        $rows = [];
        for ($i = 1; $i <= 100; $i++) {
            $rows[] = [
                'user_id' => $photo->user_id, 'filename' => "rollup-$i.jpg", 'model' => 'test',
                'verified' => 0, 'remaining' => 0, 'created_at' => now(), 'updated_at' => now(),
                'lat' => $i - 50, 'lon' => 1, 'is_public' => 1, 'datetime' => now(),
                'tile_key' => $this->grid->computeTileKey($i - 50, 1),
            ];
        }
        DB::table('photos')->insert($rows);
        $this->grid->markTilesDirty(array_column($rows, 'tile_key'));
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseCount('dirty_tiles', 1);
        $this->assertEquals(100, DB::table('clusters')->where('zoom', 6)->where('year', 0)->sum('point_count'));
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertSame('clean', $this->rollup->compare()['status']);
    }

    public function test_a_failed_tile_is_retried_only_when_due_and_never_aged_out(): void
    {
        Exceptions::fake();
        $photo = $this->photo();
        $cause = new RuntimeException('worker interrupted');
        $this->partialMock(ClusteringService::class, function ($mock) use ($cause) {
            $mock->shouldReceive('clusterTile')->once()->andThrow($cause);
        });
        $this->artisan('clustering:process-dirty')->assertFailed();
        Exceptions::assertReported(fn (RuntimeException $error) => $error === $cause);
        $this->artisan('clustering:process-dirty')->assertFailed();
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key, 'attempts' => 1]);
        $this->app->instance(ClusteringService::class, $this->grid);
        $this->travel(2)->minutes();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseCount('dirty_tiles', 0);
        $this->assertSame('clean', $this->rollup->compare()['status']);
    }

    public function test_disabled_rollup_still_reports_and_retains_failed_tiles_until_due(): void
    {
        config(['clustering.world_rollup' => false, 'clustering.years' => 'off']);
        Exceptions::fake();
        $photo = $this->photo();
        $this->partialMock(ClusteringService::class, function ($mock) {
            $mock->shouldReceive('clusterTile')->once()->andThrow(new RuntimeException('tile failed'));
        });

        $this->artisan('clustering:process-dirty')->assertFailed();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'tile failed');
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key, 'attempts' => 1]);
        $this->assertDatabaseCount('clusters', 0);
    }

    public function test_missed_revision_after_commit_recovers_on_cache_expiry(): void
    {
        $url = '/api/clusters?zoom=6';
        $this->getJson($url)->assertJsonCount(0, 'features');
        $this->photo();
        $this->grid->clusterAllTilesForZoom(8);
        $this->assertTrue($this->rollup->publish());
        $this->getJson($url)->assertJsonCount(0, 'features');
        $this->travel(301)->seconds();
        $this->getJson($url)->assertJsonCount(1, 'features');
    }

    public function test_nightly_monitor_reports_success_and_failure_without_contacting_sentry(): void
    {
        $statuses = [];
        $hub = $this->createStub(HubInterface::class);
        $client = $this->createStub(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options());
        $hub->method('getClient')->willReturn($client);
        $hub->method('captureEvent')->willReturnCallback(function (Event $event) use (&$statuses) {
            $check = $event->getCheckIn();
            $this->assertSame('map-world-compare', $check->getMonitorSlug());
            $statuses[] = (string) $check->getStatus();

            return null;
        });

        $original = SentrySdk::getCurrentHub();
        $integration = app(ConsoleSchedulingIntegration::class);
        try {
            SentrySdk::setCurrentHub($hub);
            $integration->boot();
            $comparison = collect(app(Kernel::class)->resolveConsoleSchedule()->events())
                ->first(fn ($event) => str_contains($event->command ?? '', '--compare-world'));
            foreach ([0, 1] as $exitCode) {
                $comparison->callBeforeCallbacks($this->app);
                $comparison->finish($this->app, $exitCode);
            }
        } finally {
            $integration->bootInactive();
            SentrySdk::setCurrentHub($original);
        }
        $this->assertSame(['in_progress', 'ok', 'in_progress', 'error'], $statuses);
    }

    public function test_failed_withdrawal_blocks_publication_until_the_suspect_source_is_repaired(): void
    {
        $photo = $this->photo();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->partialMock(ClusteringService::class, function ($mock) {
            $mock->shouldReceive('refreshWithdrawnLocations')->once()->andThrow(new RuntimeException('repair failed'));
        });

        try {
            $photo->update(['is_public' => false]);
            $this->fail('Expected failed withdrawal repair');
        } catch (RuntimeException $error) {
            $this->assertSame('repair failed', $error->getMessage());
        }

        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key, 'attempts' => 1]);
        $this->app->instance(ClusteringService::class, $this->grid);
        $this->artisan('clustering:process-dirty')->assertFailed();
        $this->travel(2)->minutes();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseCount('clusters', 0);
    }
}
