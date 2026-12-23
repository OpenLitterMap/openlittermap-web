<?php

namespace App\Console\Commands\Clusters;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CheckMigrationStatus extends Command
{
    protected $signature = 'clustering:check-migration';

    protected $description = 'Verify clustering tables, ordered indexes and tile coverage.';

    public function handle(): int
    {
        $this->info('📷  Photos');
        $photos = $this->checkSchema('photos', [
            'tile_key', 'cell_x', 'cell_y', 'lat', 'lon', 'is_public', 'deleted_at', 'datetime', 'map_identity_hidden',
        ], [
            'idx_photos_tile_updated' => ['tile_key', 'updated_at'],
            'photos_public_coordinates_idx' => ['is_public', 'deleted_at', 'lon', 'lat', 'datetime'],
        ]);

        if (Schema::hasColumns('photos', ['tile_key', 'lat', 'lon'])) {
            $missing = DB::table('photos')->whereNull('tile_key')
                ->whereBetween('lat', [-90, 90])->whereBetween('lon', [-180, 180])->count();

            if ($missing) {
                $this->warn("  ⚠️  Photos missing tile_key: $missing. Run php artisan clustering:update --populate");
            } else {
                $this->info('  ✅ All valid photos have tile_key');
            }
        }

        $this->newLine();
        $this->info('🗂️  Clusters');
        $clusters = $this->checkSchema('clusters', [
            'team_id', 'tile_key', 'zoom', 'year', 'cell_x', 'cell_y', 'location', 'grid_size',
            'point_count', 'lat', 'lon',
        ], [
            'primary' => ['team_id', 'tile_key', 'zoom', 'year', 'cell_x', 'cell_y'],
            'idx_clusters_spatial' => ['location'],
            'idx_zoom_tile' => ['zoom', 'tile_key'],
            'idx_team_zoom' => ['team_id', 'zoom'],
            'clusters_year_zoom_index' => ['year', 'zoom'],
        ]);

        if (Schema::hasColumn('clusters', 'tile_key') && DB::table('clusters')->whereNull('tile_key')->exists()) {
            $this->error('  ❌ Clusters with NULL tile_key require repair.');
            $clusters = false;
        }

        $this->newLine();
        $this->info('🔄  Dirty-tiles queue');
        $queue = $this->checkSchema('dirty_tiles', ['tile_key', 'changed_at', 'attempts'], [
            'primary' => ['tile_key'],
        ]);

        if (Schema::hasColumn('dirty_tiles', 'attempts')) {
            $backlog = DB::table('dirty_tiles')->count();
            $failed = DB::table('dirty_tiles')->where('attempts', '>', 0)->count();
            $this->info("  📊 Backlog: $backlog  |  Failed: $failed");
        }

        $this->newLine();
        if (! $photos || ! $clusters || ! $queue) {
            $this->error('Clustering checks failed. Check php artisan migrate:status and the errors above.');

            return self::FAILURE;
        }

        $this->info('✅ Clustering schema is valid.');

        return self::SUCCESS;
    }

    private function checkSchema(string $table, array $required, array $indexes): bool
    {
        $columns = Schema::getColumnListing($table);
        if (! $columns) {
            $this->error("  ❌ Missing table $table");

            return false;
        }

        $missing = array_diff($required, $columns);
        foreach ($missing as $column) {
            $this->error("  ❌ Missing column $table.$column");
        }

        if ($table === 'clusters') {
            $legacy = array_intersect(['point_count_abbreviated', 'created_at', 'id'], $columns);
            if ($legacy) {
                $this->warn('  ⚠️  Legacy columns present: '.implode(', ', $legacy));
            }
        }

        // Laravel aliases MySQL metadata and orders each index by column position.
        $actual = array_column(Schema::getIndexes($table), 'columns', 'name');
        $valid = ! $missing;
        foreach ($indexes as $name => $expected) {
            $label = $name === 'primary' ? 'Primary key' : $name;
            $definition = $label.' ('.implode(', ', $expected).')';
            if (! isset($actual[$name])) {
                $this->error("  ❌ Missing $table index: $definition");
                $valid = false;
            } elseif ($actual[$name] !== $expected) {
                $this->error("  ❌ Expected $definition, found (".implode(', ', $actual[$name]).')');
                $valid = false;
            } else {
                $this->info("  ✅ $definition");
            }
        }

        return $valid;
    }
}
