<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photos', function (Blueprint $table): void {
            // InnoDB appends the primary key, which breaks ties between uploads.
            $table->index(['user_id', 'created_at'], 'photos_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table): void {
            $table->dropIndex('photos_user_created_idx');
        });
    }
};
