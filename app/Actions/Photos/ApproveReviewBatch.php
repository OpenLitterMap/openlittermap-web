<?php

namespace App\Actions\Photos;

use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Metrics\MetricsService;
use App\Services\Redis\RedisKeys;
use App\Services\Tags\ReviewTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class ApproveReviewBatch
{
    public function __construct(private ApprovePhotosAction $approve, private MetricsService $metrics) {}

    /** Lock in ID order even when two reviewers are reviewing each other. */
    public function lockParticipants(int $adminId, int $ownerId): array
    {
        $users = User::withoutGlobalScope('photosCount')->without('team')
            ->whereIn('id', [$adminId, $ownerId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$users->get($adminId), $users->get($ownerId)];
    }

    /** Caller holds the reviewer and contributor locks inside the approval transaction. */
    public function run(Builder $eligible, array $revisions, int $adminId, callable $revisionFor): array
    {
        $eligible->whereKey(array_keys($revisions))->with([
            // Use current reads for both levels even under repeatable-read isolation.
            'photoTags' => fn ($tags) => $tags->orderBy('id')->lockForUpdate(),
            'photoTags.extraTags' => fn ($extras) => $extras->orderBy('id')->lockForUpdate(),
            ...ReviewTags::RELATIONS,
        ]);
        $photos = $this->approve->run($eligible, matches: function (Photo $photo) use ($revisions, $revisionFor) {
            $revision = $revisionFor($photo, ReviewTags::forPhoto($photo));

            return $revision !== null && $revisions[$photo->id] === $revision;
        });

        $changed = false;
        foreach ($photos as $photo) {
            // Tagging already awarded the contribution. No verification event or Littercoin replay.
            if ($this->metrics->processLockedPhoto($photo)) {
                $changed = true;
            }
        }
        if ($photos->isNotEmpty()) {
            DB::table('users')->where('id', $adminId)->increment('xp', $photos->count());
        }

        return [$photos->modelKeys(), $changed];
    }

    /** Publish the absolute score so a retry cannot increment Redis twice. */
    public static function syncReviewerXp(int $adminId): void
    {
        DB::transaction(function () use ($adminId): void {
            $xp = DB::table('users')->where('id', $adminId)->lockForUpdate()->value('xp');
            if ($xp !== null) {
                Redis::zadd(RedisKeys::xpRanking(RedisKeys::global()), $xp, (string) $adminId);
                Redis::hset(RedisKeys::stats(RedisKeys::user($adminId)), 'xp', $xp);
            }
        });
    }
}
