<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        $this->markHistoricalContributions();
    }

    public function markHistoricalContributions(): void
    {
        // Existing community tags and teacher approvals already counted, even if metrics are missing.
        // Never reconstruct balances by replaying the backlog. Leave pending school photos eligible.
        DB::table('photos as p')->leftJoin('teams as t', 'p.team_id', '=', 't.id')
            ->leftJoin('team_types as tt', 't.type_id', '=', 'tt.id')
            ->whereNotNull('p.summary')
            ->where(fn ($q) => $q->whereNotNull('p.team_approved_at')
                ->orWhereRaw("COALESCE(NULLIF(t.type_name, ''), tt.team, 'community') <> 'school'"))
            ->select('p.id as photo_id')
            ->chunkById(5000, fn ($rows) => DB::table('photo_reward_claims')
                ->insertOrIgnore($rows->map(fn ($row) => (array) $row)->all()), 'p.id', 'photo_id');
    }

    public function down(): void
    {
        Schema::dropIfExists('littercoin_progress');
        Schema::dropIfExists('photo_reward_claims');
    }
};
