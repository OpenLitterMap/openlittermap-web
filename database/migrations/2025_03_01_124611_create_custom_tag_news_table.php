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
        Schema::create('custom_tags_new', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->boolean('approved')->default(false);
            $table->unsignedInteger('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
            $table->timestamps();

            $table->index(['key', 'id'], 'idx_tag_id_covering');
            $table->index('created_by', 'idx_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('custom_tags_new', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);
        });

        Schema::dropIfExists('custom_tags_new');
    }
};
