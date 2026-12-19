<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillPhotoRewardClaims extends Command
{
    protected $signature = 'littercoin:backfill-reward-claims';
    protected $description = 'Mark tagged photos as counted during the initial Littercoin migration, while writes and workers are paused';

    /**
     * Existing tagged photos already counted, even if metrics are missing.
     * Retry only before writes resume. A later run could claim a pending reward.
     */
    public function handle(): void
    {
        $claimed = 0;

        DB::table('photos')->whereNotNull('summary')->select('id as photo_id')
            ->chunkById(5000, function ($rows) use (&$claimed) {
                $claimed += DB::table('photo_reward_claims')
                    ->insertOrIgnore($rows->map(fn ($row) => (array) $row)->all());
            }, 'id', 'photo_id');

        $this->info("Recorded {$claimed} new claims.");
    }
}
