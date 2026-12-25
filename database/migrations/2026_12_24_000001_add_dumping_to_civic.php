<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $object = DB::table('litter_objects')->where('key', 'dumping')->first();
            if ($object === null) {
                // Fresh installs seed the catalogue after migrations.
                return;
            }
            if ($object->retired_at !== null) {
                throw new RuntimeException('Cannot add a retired dumping object to Civic.');
            }

            $categories = DB::table('categories')->whereIn('key', ['civic', 'dumping'])->pluck('id');
            $types = DB::table('litter_object_types')->whereIn('key', ['small', 'medium', 'large'])->pluck('id');
            if ($categories->count() !== 2 || $types->count() !== 3) {
                throw new RuntimeException('Check the Civic and Dumping categories and the three dumping sizes.');
            }

            foreach ($categories as $categoryId) {
                $pair = ['category_id' => $categoryId, 'litter_object_id' => $object->id];
                $linkId = DB::table('category_litter_object')->where($pair)->value('id')
                    ?? DB::table('category_litter_object')->insertGetId($pair + ['created_at' => now(), 'updated_at' => now()]);

                DB::table('category_object_types')->insertOrIgnore($types->map(fn (int $typeId) => [
                    'category_litter_object_id' => $linkId,
                    'litter_object_type_id' => $typeId,
                ])->all());
            }
        });
    }

    public function down(): void
    {
        // Deleting a catalogue link could cascade to observations and saved quick tags.
    }
};
