<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tag_migration_runs', function (Blueprint $table): void {
            $table->string('source_category')->nullable();
            $table->string('destination_category')->nullable();
        });

        Schema::create('tag_category_moves', function (Blueprint $table): void {
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('litter_object_id');
            $table->unsignedBigInteger('destination_clo_id');
            $table->unsignedBigInteger('type_id')->nullable();
            $table->primary(['category_id', 'litter_object_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tag_category_moves');
        Schema::table('tag_migration_runs', function (Blueprint $table): void {
            $table->dropColumn(['source_category', 'destination_category']);
        });
    }
};
