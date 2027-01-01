<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_approval_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('photo_id');
            // Non-null only while running or paused. A contributor can have just one active run.
            $table->unsignedBigInteger('active_user_id')->nullable()->unique();
            $table->boolean('was_trusted');
            $table->string('state', 16)->default('preview');
            $table->timestamp('expires_at');
            $table->string('pause_reason', 32)->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('approved')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->boolean('sync_xp')->default(false);
            $table->boolean('metrics_changed')->default(false);
            $table->string('mail_status', 16)->default('pending');
            $table->timestamps();
            $table->index(['user_id', 'state']);
            $table->index(['state', 'updated_at']);
            $table->index(['mail_status', 'updated_at']);
        });

        Schema::create('photo_approval_items', function (Blueprint $table): void {
            $table->foreignId('run_id')->constrained('photo_approval_runs')->cascadeOnDelete();
            // Preserve the audit even if a photo is subsequently removed.
            $table->unsignedBigInteger('photo_id');
            $table->char('revision', 64);
            $table->string('outcome', 12)->nullable();
            $table->primary(['run_id', 'photo_id']);
            $table->index(['run_id', 'outcome', 'photo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_approval_items');
        Schema::dropIfExists('photo_approval_runs');
    }
};
