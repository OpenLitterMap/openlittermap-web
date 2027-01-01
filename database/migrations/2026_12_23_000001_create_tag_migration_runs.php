<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tag_migration_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('admin_id');
            $table->string('old_key');
            $table->string('new_key');
            $table->string('type_key')->nullable();
            $table->char('revision', 64);
            $table->unsignedInteger('total_rows');
            $table->string('state', 16);
            $table->boolean('active')->nullable()->unique();
            $table->mediumText('output')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tag_migration_runs');
    }
};
