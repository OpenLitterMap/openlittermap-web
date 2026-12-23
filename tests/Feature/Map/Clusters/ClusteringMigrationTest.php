<?php

namespace Tests\Feature\Map\Clusters;

use App\Models\Photo;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClusteringMigrationTest extends TestCase
{
    // MySQL ALTER TABLE commits implicitly. Recreate the guarded test schema for the next test.
    public function beginDatabaseTransaction(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    private function migration()
    {
        return require database_path('migrations/2026_12_21_000005_add_datetime_to_public_map_coordinates_index.php');
    }

    private function coordinates(): ?array
    {
        return array_column(Schema::getIndexes('photos'), 'columns', 'name')['photos_public_coordinates_idx'] ?? null;
    }

    public function test_already_current_install_is_unchanged_and_checker_recognises_composite_primary_key(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->assertSame(['is_public', 'deleted_at', 'lon', 'lat', 'datetime'], $this->coordinates());

        $photo = Photo::factory()->create(['lat' => 51.9, 'lon' => -8.4]);
        DB::table('photos')->where('id', $photo->id)->update(['tile_key' => null]);

        $this->artisan('clustering:check-migration')
            ->expectsOutputToContain('Photos missing tile_key: 1')
            ->expectsOutputToContain('Primary key (team_id, tile_key, zoom, year, cell_x, cell_y)')
            ->doesntExpectOutputToContain('idx_photos_verified_tile')
            ->assertSuccessful();
    }

    public function test_four_column_production_index_is_detected_extended_and_restored(): void
    {
        DB::statement('ALTER TABLE photos DROP INDEX photos_public_coordinates_idx,
            ADD INDEX photos_public_coordinates_idx (is_public, deleted_at, lon, lat)');
        $this->artisan('clustering:check-migration')
            ->expectsOutputToContain('Expected photos_public_coordinates_idx (is_public, deleted_at, lon, lat, datetime)')
            ->assertFailed();

        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame(['is_public', 'deleted_at', 'lon', 'lat', 'datetime'], $this->coordinates());
        $this->artisan('clustering:check-migration')->assertSuccessful();
        $migration->down();
        $this->assertSame(['is_public', 'deleted_at', 'lon', 'lat'], $this->coordinates());
    }

    public function test_missing_index_is_created_and_rollback_removes_only_that_index(): void
    {
        DB::statement('ALTER TABLE photos DROP INDEX photos_public_coordinates_idx');
        $this->artisan('clustering:check-migration')
            ->expectsOutputToContain('Missing photos index: photos_public_coordinates_idx')
            ->assertFailed();

        $migration = $this->migration();
        $migration->up();
        $this->assertSame(['is_public', 'deleted_at', 'lon', 'lat', 'datetime'], $this->coordinates());
        $migration->down();
        $this->assertNull($this->coordinates());
        $this->assertTrue(Schema::hasIndex('photos', 'idx_photos_tile_updated'));
    }

    public function test_unexpected_index_is_preserved_for_manual_review(): void
    {
        DB::statement('ALTER TABLE photos DROP INDEX photos_public_coordinates_idx,
            ADD INDEX photos_public_coordinates_idx (lon, lat, is_public, deleted_at)');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected photos_public_coordinates_idx');
        try {
            $this->migration()->up();
        } finally {
            $this->assertSame(['lon', 'lat', 'is_public', 'deleted_at'], $this->coordinates());
        }
    }

    public function test_checker_reports_missing_and_misordered_keys_and_incomplete_tables_without_querying_missing_columns(): void
    {
        DB::statement('ALTER TABLE clusters DROP PRIMARY KEY, DROP INDEX idx_team_zoom,
            DROP INDEX clusters_year_zoom_index, ADD INDEX clusters_year_zoom_index (zoom, year)');
        DB::statement('ALTER TABLE dirty_tiles DROP COLUMN attempts');
        $this->artisan('clustering:check-migration')
            ->expectsOutputToContain('Missing clusters index: Primary key (team_id, tile_key, zoom, year, cell_x, cell_y)')
            ->expectsOutputToContain('Missing clusters index: idx_team_zoom')
            ->expectsOutputToContain('Expected clusters_year_zoom_index (year, zoom), found (zoom, year)')
            ->expectsOutputToContain('Missing column dirty_tiles.attempts')
            ->doesntExpectOutputToContain('Clustering schema is valid')
            ->assertFailed();
    }
}
