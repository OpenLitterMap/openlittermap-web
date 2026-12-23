<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ORIGINAL = ['is_public', 'deleted_at', 'lon', 'lat'];
    private const CURRENT = [...self::ORIGINAL, 'datetime'];

    // Keep rollback local to this index. Fresh installs already have the full index.
    private const CREATED = '2026_12_21_000005 created';
    private const EXTENDED = '2026_12_21_000005 extended';

    public function up(): void
    {
        $index = $this->index();
        $columns = $index->pluck('col')->all();
        if ($columns === self::CURRENT) {
            return;
        }

        if ($columns && ($columns !== self::ORIGINAL || ! $index->first()->allows_duplicates)) {
            throw new RuntimeException('Unexpected photos_public_coordinates_idx definition. Inspect SHOW INDEX FROM photos before retrying.');
        }

        $drop = $columns ? 'DROP INDEX photos_public_coordinates_idx,' : '';
        $comment = $columns ? self::EXTENDED : self::CREATED;
        DB::statement("ALTER TABLE photos
            $drop
            ADD INDEX photos_public_coordinates_idx (is_public, deleted_at, lon, lat, datetime) COMMENT '$comment',
            ALGORITHM=INPLACE, LOCK=NONE");
    }

    public function down(): void
    {
        $index = $this->index();
        if ($index->pluck('col')->all() !== self::CURRENT || ! $index->first()->allows_duplicates) {
            return;
        }

        $comment = $index->first()->marker;
        if (! in_array($comment, [self::CREATED, self::EXTENDED], true)) {
            return;
        }

        $restore = $comment === self::EXTENDED
            ? 'ADD INDEX photos_public_coordinates_idx (is_public, deleted_at, lon, lat),'
            : '';
        DB::statement("ALTER TABLE photos
            DROP INDEX photos_public_coordinates_idx,
            $restore
            ALGORITHM=INPLACE, LOCK=NONE");
    }

    private function index(): Collection
    {
        return DB::table('information_schema.statistics')->useWritePdo()
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', 'photos')
            ->where('index_name', 'photos_public_coordinates_idx')
            ->orderBy('seq_in_index')
            ->get(['column_name as col', 'index_comment as marker', 'non_unique as allows_duplicates']);
    }
};
