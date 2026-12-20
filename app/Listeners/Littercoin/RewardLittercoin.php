<?php

namespace App\Listeners\Littercoin;

use App\Events\Littercoin\LittercoinMined;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Littercoin;
use App\Services\Redis\RedisKeys;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Redis;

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

        $key = RedisKeys::stats(RedisKeys::user($event->user_id));
        $progress = Redis::hincrby($key, 'littercoin_progress', 1);
        if ($progress % 100 !== 0) {
            return;
        }

        try {
            $coin = Littercoin::firstOrCreate([
                'user_id' => $event->user_id,
                'photo_id' => $event->photo_id,
            ]);
        } catch (\Throwable $e) {
            // Let the queue retry the contribution without skipping the threshold.
            Redis::hincrby($key, 'littercoin_progress', -1);
            throw $e;
        }

        // Subtract the completed hundred so concurrent contributions carry over.
        Redis::hincrby($key, 'littercoin_progress', -100);
        if ($coin->wasRecentlyCreated) {
            event(new LittercoinMined($event->user_id, '100-images-verified'));
        }
    }
}
