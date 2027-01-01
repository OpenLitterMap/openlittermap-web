<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('brandslist', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->boolean('is_custom')->default(true);
            $table->timestamps();

            $table->index(['key', 'id'], 'idx_key_id_covering');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('brandslist');
    }
};
