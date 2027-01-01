<?php

use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CategoryObject;
use App\Models\Litter\Tags\LitterObject;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $categoryId = Category::where('key', 'other')->value('id');
            if ($categoryId === null) {
                // Fresh installs populate the catalogue from TagsConfig after migrations.
                return;
            }

            $object = LitterObject::firstOrCreate(['key' => 'random_litter']);
            if ($object->retired_at !== null) {
                throw new RuntimeException('The random_litter destination is retired. Review its replacement first.');
            }

            CategoryObject::firstOrCreate([
                'category_id' => $categoryId,
                'litter_object_id' => $object->id,
            ]);
        });
    }

    public function down(): void
    {
        // Deleting a catalogue link can cascade to observations that now use it.
    }
};
