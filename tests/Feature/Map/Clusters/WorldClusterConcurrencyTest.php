<?php

namespace Tests\Feature\Map\Clusters;

use App\Models\Photo;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\ClusterJobLock;
use App\Services\Clustering\WorldClusterRollup;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorldClusterConcurrencyTest extends TestCase
{
    /** Keep CreatesApplication's safety guard, but allow real commits visible to the second session. */
    protected function refreshTestDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[Kernel::class]->setArtisan(null);
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('competitor');
            DB::table('clusters')->delete();
            DB::table('dirty_tiles')->delete();
            DB::table('photos')->delete();
        } finally {
            parent::tearDown();
        }
    }

    private function seedSource(): Photo
    {
        config(['clustering.world_rollup' => true, 'database.connections.competitor' => config('database.connections.mysql')]);
        $photo = Photo::factory()->create(['lat' => 51.9, 'lon' => -8.4, 'is_public' => true, 'datetime' => '2021-08-03']);
        app(ClusteringService::class)->clusterTile($photo->tile_key);
        DB::table('dirty_tiles')->delete();
        $this->assertSame(0, DB::transactionLevel());
        $other = DB::connection('competitor');
        $this->assertNotSame(DB::selectOne('SELECT CONNECTION_ID() id')->id, $other->selectOne('SELECT CONNECTION_ID() id')->id);
        $this->assertTrue($other->table('photos')->where('id', $photo->id)->exists());

        return $photo;
    }

    public static function partitions(): array
    {
        return ['all time' => [0], 'annual' => [2021]];
    }

    #[DataProvider('partitions')]
    public function test_withdrawal_after_preview_cannot_be_restored_by_the_publisher(int $year): void
    {
        config(['clustering.years' => $year ? 'on' : 'off']);
        $photo = $this->seedSource();
        $withdrawn = false;
        DB::listen(function (QueryExecuted $event) use (&$withdrawn, $photo) {
            if ($withdrawn || ! str_starts_with($event->sql, 'EXPLAIN ')) {
                return;
            }
            $withdrawn = true;
            $default = DB::getDefaultConnection();
            try {
                DB::setDefaultConnection('competitor');
                Photo::findOrFail($photo->id)->update(['is_public' => false]);
            } finally {
                DB::setDefaultConnection($default);
            }
        });

        $this->assertFalse(app(WorldClusterRollup::class)->publish($year));
        $this->assertTrue($withdrawn);
        $this->assertDatabaseCount('clusters', 0);
    }

    #[DataProvider('partitions')]
    public function test_withdrawal_waiting_on_the_first_publication_removes_the_new_world_cells(int $year): void
    {
        config(['clustering.years' => $year ? 'on' : 'off']);
        $photo = $this->seedSource();
        $row = (array) DB::table('clusters')->where('zoom', 8)->where('year', 0)->first();
        unset($row['location']);
        DB::table('clusters')->insert(['team_id' => 42] + $row);
        $child = new Process([PHP_BINARY, '-r', <<<'CHILD'
            require 'vendor/autoload.php';
            (new class { use Tests\CreatesApplication; })->createApplication();
            $db = Illuminate\Support\Facades\DB::connection();
            $db->statement('SET SESSION innodb_lock_wait_timeout = 8');
            $db->transaction(function () use ($db, $argv) {
                $photo = App\Models\Photo::findOrFail($argv[1]);
                $db->beforeExecuting(function ($sql) {
                    if (str_contains($sql, 'from ' . chr(96) . 'clusters') && str_contains($sql, 'for update')) {
                        echo "withdrawing\n";
                        flush();
                    }
                });
                $photo->update(['is_public' => false]);
            });
            CHILD, (string) $photo->id], base_path(), [
            'CLUSTERING_YEARS' => $year ? 'on' : 'off',
            'APP_ENV' => 'testing', 'DB_DATABASE' => 'olm_test', 'CACHE_DRIVER' => 'array',
            'REDIS_DB' => '2', 'QUEUE_CONNECTION' => 'sync', 'BROADCAST_DRIVER' => 'null',
        ]);
        $child->setTimeout(15);
        $locked = false;
        DB::listen(function (QueryExecuted $event) use ($child, &$locked, $year) {
            if ($locked || ! str_starts_with($event->sql, 'select') || ! str_contains($event->sql, 'FOR SHARE')) {
                return;
            }
            $locked = true;
            $other = DB::connection('competitor');
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach ([[42, 8], [0, 10]] as [$team, $level]) {
                $this->assertSame(1, $other->table('clusters')->where('team_id', $team)
                    ->where('zoom', $level)->where('year', 0)->increment('point_count'));
            }
            try {
                $other->table('clusters')->where('team_id', 0)->where('zoom', 8)->where('year', $year)->increment('point_count');
                $this->fail('Source rows were not locked.');
            } catch (QueryException $error) {
                $this->assertEquals(1205, $error->errorInfo[1]);
            }
            $child->start();
            $this->assertTrue($child->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'withdrawing')), $child->getErrorOutput());
        });

        try {
            $this->assertTrue(app(WorldClusterRollup::class)->publish($year));
            $this->assertTrue($locked);
            $this->assertSame(0, $child->wait(), $child->getErrorOutput());
            $this->assertDatabaseMissing('clusters', ['team_id' => 0]);
            $this->assertFalse(app(WorldClusterRollup::class)->publish($year));
        } finally {
            $child->stop(0);
        }
    }

    public function test_public_rebuild_lock_excludes_a_dirty_worker_on_another_connection(): void
    {
        $this->seedSource();
        $default = DB::getDefaultConnection();
        ClusterJobLock::run(0, function () use ($default) {
            try {
                DB::setDefaultConnection('competitor');
                $this->artisan('clustering:process-dirty')
                    ->expectsOutputToContain('Another public cluster job')->assertSuccessful();
            } finally {
                DB::setDefaultConnection($default);
            }
        });
        $this->assertDatabaseMissing('clusters', ['zoom' => 6]);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseHas('clusters', ['zoom' => 6]);
    }
}
