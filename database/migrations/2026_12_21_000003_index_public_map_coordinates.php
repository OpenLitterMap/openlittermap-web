<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            // Cover both all-time and capture-year cell repairs after a withdrawal.
            $table->index(['is_public', 'deleted_at', 'lon', 'lat', 'datetime'], 'photos_public_coordinates_idx');
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            $table->dropIndex('photos_public_coordinates_idx');
        });
    }
};
