<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_reward_claims', function (Blueprint $table) {
            $table->unsignedBigInteger('photo_id')->primary();
        });
        Schema::create('littercoin_progress', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedTinyInteger('progress');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('littercoin_progress');
        Schema::dropIfExists('photo_reward_claims');
    }
};
