<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            // Cover the public map cell aggregates used when an upload is withdrawn.
            $table->index(['is_public', 'deleted_at', 'lon', 'lat'], 'photos_public_coordinates_idx');
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            $table->dropIndex('photos_public_coordinates_idx');
        });
    }
};
