<?php

namespace Tests\Feature\Map\Clusters;

use App\Models\Photo;
use App\Services\Clustering\AnnualClusters;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\MapYear;
use App\Services\Clustering\WorldClusterRollup;
use App\Services\Points\PublicMapCache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class AnnualClustersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['clustering.years' => 'on', 'clustering.world_rollup' => false]);
    }

    private function photo(string $date, array $extras = []): Photo
    {
        return Photo::factory()->create($extras + [
            'is_public' => true, 'verified' => 0, 'lat' => 52.15, 'lon' => -8.13, 'datetime' => $date,
        ]);
    }

    private function assertYear(int $year, int $count): void
    {
        foreach (config('clustering.zoom_levels.all') as $zoom) {
            $this->assertEquals($count, DB::table('clusters')->where('team_id', 0)
                ->where(compact('year', 'zoom'))->sum('point_count'), "$year zoom $zoom");
        }
    }

    public function test_public_coordinates_index_covers_annual_withdrawal_repairs(): void
    {
        $this->assertTrue(Schema::hasIndex('photos', ['is_public', 'deleted_at', 'lon', 'lat', 'datetime']));
    }

    public function test_late_uploads_date_and_location_corrections_and_withdrawals(): void
    {
        $photo = $this->photo('2019-12-31 23:59:59');
        $this->photo('2020-02-29', ['is_public' => false]);
        $this->photo('2020-01-01', ['deleted_at' => now()]);
        $this->photo('2016-01-01');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2019, 1);
        $this->assertYear(2020, 0);
        $this->assertDatabaseMissing('clusters', ['zoom' => 6, 'year' => 0]);
        $this->assertDatabaseHas('clusters', ['zoom' => 16, 'year' => 0, 'point_count' => 2]);
        $photo->update(['datetime' => '2020-02-29']);
        $this->assertYear(2019, 0);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2020, 1);
        $photo->update(['datetime' => '2021-01-01', 'lat' => 10]);
        $this->assertYear(2020, 0);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2021, 1);
        $this->getJson('/api/clusters?zoom=6&year=2021')->assertJsonCount(1, 'features');
        $photo->update(['is_public' => false]);
        $this->assertYear(2021, 0);
        $this->getJson('/api/clusters?zoom=6&year=2021')->assertJsonCount(0, 'features');
        $photo->update(['is_public' => true]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2021, 1);
        $photo->delete();
        $this->assertYear(2021, 0);
    }

    public function test_repeated_backfill_read_only_audit_and_isolated_repair(): void
    {
        config(['clustering.world_rollup' => true]);
        $this->photo('2017-01-01');
        $this->photo('2016-12-31');
        $this->photo('2021-05-01');
        $this->photo('2021-05-02');
        $this->photo('2021-05-03', ['lat' => 52.45]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(0, 5);
        $this->assertYear(2021, 3);
        $this->assertSame('clean', app(WorldClusterRollup::class)->compare()['status']);
        $audit = app(AnnualClusters::class);
        $this->assertSame('clean', $audit->compare([2021])['status']);
        $this->artisan('clustering:year --all')->assertSuccessful();
        $this->artisan('clustering:year --all')->assertSuccessful();
        $this->assertYear(2017, 1);
        $this->assertYear(2021, 3);
        $this->assertYear(0, 5);
        $this->artisan('clustering:year --all --compare')->assertSuccessful();
        DB::table('clusters')->where('year', 2021)->where('zoom', 8)->delete();
        DB::table('clusters')->where('year', 2021)->where('zoom', 6)->update(['lat' => 15]);
        DB::table('clusters')->where('year', 2021)->where('zoom', 14)->update(['cell_x' => 123]);
        $diff = $audit->compare([2021]);
        $this->assertSame(1, $diff['excluded']);
        $this->assertGreaterThan(0, $diff['errors'][2021][8]->missing);
        $this->assertGreaterThan(0, $diff['errors'][2021][6]->changed);
        $this->assertGreaterThan(0, $diff['errors'][2021][14]->extra);
        $this->artisan('clustering:year --year=2021 --compare')->assertFailed();
        $this->assertDatabaseMissing('clusters', ['year' => 2021, 'zoom' => 8]);
        $this->artisan('clustering:year --year=2021')->assertSuccessful();
        $this->assertYear(0, 5);
        $this->assertYear(2017, 1);
        $this->assertSame('clean', $audit->compare([2021])['status']);
    }

    public function test_january_rollover_empty_year_and_first_upload_without_rollover(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 31));
        $this->photo('2027-01-01');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2027, 0);
        $this->travelTo(now('UTC')->setDate(2027, 1, 1)->setTime(0, 1));
        $event = collect(app(Kernel::class)->resolveConsoleSchedule()->events())
            ->first(fn ($e) => str_contains($e->command, 'clustering:year --current'));
        $this->assertSame('1 0 1 1 *', $event->expression);
        $this->artisan('clustering:year --current')->assertSuccessful();
        $this->artisan('clustering:year --current')->assertSuccessful();
        $this->assertYear(2027, 1);
        $this->travelTo(now('UTC')->setDate(2028, 1, 1));
        $this->getJson('/api/clusters/years')->assertOk()->assertJsonFragment(['year' => 2028, 'photos' => 0]);
        $this->photo('2028-01-01');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2028, 1);
    }

    public function test_build_mode_read_gate_validation_and_cache_isolation(): void
    {
        config(['clustering.years' => 'build', 'clustering.world_rollup' => true]);
        $this->photo('2020-12-31 23:59:59');
        $this->photo('2021-01-01');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $url = '/api/clusters?zoom=6';
        $this->getJson('/api/clusters/years')->assertNotFound();
        $this->getJson($url.'&year=2021')->assertJsonPath('features.0.properties.point_count', 2);
        config(['clustering.years' => 'on']);
        foreach (['0', '-1', '2016', '123x', '', MapYear::current() + 1] as $year) {
            $this->getJson($url.'&year='.$year)->assertUnprocessable();
        }
        $this->getJson($url.'&year=2021')->assertJsonPath('features.0.properties.point_count', 1);
        $this->getJson($url.'&year=2018')->assertJsonCount(0, 'features');
        $this->getJson($url)->assertJsonPath('features.0.properties.point_count', 2);
        $this->getJson('/api/clusters/years')->assertJsonFragment(['year' => 2021, 'photos' => 1]);
        $this->get('/global')->assertOk()->assertSee('window.mapYears');
        $this->artisan('clustering:year --current --all')->assertExitCode(2);
        $this->artisan('clustering:year --year=0')->assertExitCode(2);
    }

    public function test_terminal_progress_reports_completed_work_and_keeps_audits_machine_readable(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 5, 1));
        $this->photo('2021-08-01');
        $commands = Artisan::all();
        $options = ['capture_stderr_separately' => true, 'decorated' => true];
        $years = new CommandTester($commands['clustering:year']);
        $this->assertSame(0, $years->execute(['--all' => true], $options));
        $this->assertStringContainsString('50%] Rebuilt public clusters for 2021.', $years->getDisplay());
        $this->assertStringContainsString('100%] Rebuilt public clusters for 2026.', $years->getDisplay());
        $this->assertStringContainsString('90/90', $years->getErrorOutput());

        $update = new CommandTester($commands['clustering:update']);
        $this->assertSame(0, $update->execute(['--all' => true], $options));
        $this->assertStringContainsString('100%] ✓ Zoom 16', $update->getDisplay());
        $worker = new CommandTester($commands['clustering:process-dirty']);
        $this->assertSame(0, $worker->execute([], $options));
        $this->assertStringContainsString('Dirty tiles', $worker->getErrorOutput());
        $this->assertStringContainsString('Annual world levels', $worker->getErrorOutput());

        foreach ([[$years, ['--year' => '2021', '--compare' => true]], [$update, ['--compare-world' => true]]] as [$command, $args]) {
            $this->assertSame(0, $command->execute($args, $options));
            $this->assertStringContainsString('100%', $command->getErrorOutput());
            $this->assertSame('clean', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        }
    }

    public function test_missing_tile_keys_stop_the_full_build_before_any_year_changes(): void
    {
        $this->photo('2017-01-01');
        $missing = $this->photo('2025-03-01');
        DB::table('photos')->where('id', $missing->id)->update(['tile_key' => null]);

        $this->artisan('clustering:year --all')
            ->expectsOutputToContain('Missing tile keys for 2025. No years changed.')
            ->doesntExpectOutputToContain('100%')
            ->assertFailed();
        $this->assertDatabaseCount('clusters', 0);
        $this->artisan('clustering:year --year=2017')->assertSuccessful();
        $this->assertYear(2017, 1);
        $this->artisan('clustering:update --populate --all')->assertSuccessful();
        $this->assertYear(2017, 1);
        $this->artisan('clustering:year --all')->assertSuccessful();
        $this->assertYear(2025, 1);
        $this->assertYear(0, 2);
    }

    public function test_failed_backfill_preserves_old_cells_and_unrelated_teams(): void
    {
        $p = $this->photo('2021-04-04');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $row = (array) DB::table('clusters')->where('year', 2021)->first();
        unset($row['location']);
        DB::table('clusters')->insert(['team_id' => 45] + $row);
        $this->photo('2021-04-05');
        $grid = $this->partialMock(ClusteringService::class);
        $grid->shouldReceive('yearQuery')->with(10, 2021)->andThrow(new \RuntimeException('interrupted'));
        try {
            app(AnnualClusters::class)->rebuild(2021);
            $this->fail('Expected an interrupted replacement');
        } catch (\RuntimeException $e) {
            $this->assertSame('interrupted', $e->getMessage());
        }
        $this->assertYear(2021, 1);
        $this->assertDatabaseHas('clusters', ['team_id' => 45, 'year' => 2021]);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $p->tile_key]);
    }

    public function test_idle_recovery_and_failed_tiles_keep_the_annual_world_paused(): void
    {
        $p = $this->photo('2019-01-01');
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $version = PublicMapCache::clusterVersion();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertSame($version, PublicMapCache::clusterVersion());
        DB::table('clusters')->where('year', 2019)->where('zoom', 4)->delete();
        app(ClusteringService::class)->markTileDirty($p->tile_key, true);
        $this->artisan('clustering:process-dirty')->assertFailed();
        $this->assertDatabaseMissing('clusters', ['year' => 2019, 'zoom' => 4]);
        $this->travel(2)->minutes();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2019, 1);
        DB::table('clusters')->where('year', 2019)->where('zoom', 6)->delete();
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertYear(2019, 1);
    }
}
