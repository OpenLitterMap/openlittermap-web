<?php

namespace App\Listeners\Littercoin;

use App\Events\Littercoin\LittercoinMined;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Littercoin;
use App\Models\Users\User;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\DB;

class RewardLittercoin implements ShouldQueueAfterCommit
{
    public function shouldQueue(TagsVerifiedByAdmin $event): bool
    {
        return $event->rewardEligible;
    }

    public function handle(TagsVerifiedByAdmin $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }

        $mined = DB::transaction(function () use ($event) {
            $user = User::withoutGlobalScope('photosCount')->without('team')->lockForUpdate()->find($event->user_id, ['id']);
            if (! $user) {
                return false;
            }
            if (! DB::table('photo_reward_claims')->insertOrIgnore(['photo_id' => $event->photo_id])) {
                return false;
            }

            // Import the existing balance once. The durable claim and balance advance together.
            $progress = ($user->littercoin_progress + 1) % 100;
            DB::table('littercoin_progress')->upsert(
                [['user_id' => $user->id, 'progress' => $progress]], ['user_id'], ['progress']
            );
            if ($progress === 0) {
                Littercoin::firstOrCreate(['user_id' => $event->user_id, 'photo_id' => $event->photo_id]);
                return true;
            }

            return false;
        }, 3);

        if ($mined) {
            event(new LittercoinMined($event->user_id, '100-images-verified'));
        }
    }
}
