<?php

namespace App\Services;

use App\Actions\Photos\ApproveReviewBatch;
use App\Jobs\EvaluateUserAchievements;
use App\Models\AdminActionLog;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Models\Users\User;
use App\Services\Admin\AdminReviewFilters;
use App\Services\Tags\ReviewTags;
use Illuminate\Support\Facades\DB;

final class PhotoApprovalService
{
    public function __construct(private ApproveReviewBatch $batch) {}

    /** Caller holds the owner lock. Use a current read even after taking a snapshot. */
    private function ensureIdle(int $userId): void
    {
        abort_if(PhotoApprovalRun::where('active_user_id', $userId)->lockForUpdate()->first(['id']),
            409, 'A review is already in progress.');
    }

    /** Approve only the supplied tiles, never a new page calculated from an offset. */
    public function approvePage(int $userId, int $adminId, AdminReviewFilters $filters, array $revisions): array
    {
        return DB::transaction(function () use ($adminId, $userId, $filters, $revisions) {
            [$admin, $owner] = $this->batch->lockParticipants($adminId, $userId);
            abort_unless($admin && $owner, 404);
            $this->ensureIdle($userId);
            abort_if(Photo::whereKey(array_keys($revisions))->where('user_id', '!=', $userId)->exists(),
                422, 'Select photos from one contributor.');

            $eligible = $filters->apply(Photo::awaitingAdminReview()->where('user_id', $userId));
            [$ids, $changed] = $this->batch->run($eligible, $revisions, $adminId, ReviewTags::pageRevision(...));
            $result = ['approved' => count($ids), 'skipped' => count($revisions) - count($ids)];

            if ($ids) {
                AdminActionLog::record('photo_approval.page', $userId, $result + [
                    'photo_ids' => $ids, 'xp' => count($ids),
                ], $adminId);
                DB::afterCommit(function () use ($adminId, $userId, $changed): void {
                    ApproveReviewBatch::syncReviewerXp($adminId);
                    if ($changed) {
                        EvaluateUserAchievements::dispatch($userId);
                    }
                });
            }

            return $result;
        }, 3);
    }

    /** Keep just the saved digests while hashing the backlog, before locking the contributor. */
    private function snapshot(int $userId, int $photoId, string $revision): array
    {
        $snapshot = [];
        Photo::awaitingAdminReview()->where('user_id', $userId)
            ->with(ReviewTags::RELATIONS)
            ->chunkById(250, function ($photos) use ($photoId, $revision, &$snapshot): void {
                foreach ($photos as $photo) {
                    $tags = ReviewTags::forPhoto($photo);
                    if ($photo->id === $photoId) {
                        abort_unless(ReviewTags::revision($photo, $tags) === $revision, 409,
                            'This photo has changed. Refresh the queue before continuing.');
                    }
                    $snapshot[$photo->id] = ReviewTags::approvalRevision($photo, $tags);
                }
            });
        abort_if($snapshot && ! isset($snapshot[$photoId]), 409, 'This photo is no longer in the contributor’s queue.');

        return $snapshot;
    }

    private function lockOwner(int $userId): User
    {
        return User::withoutGlobalScope('photosCount')->without('team')->lockForUpdate()->findOrFail($userId);
    }

    public function preview(int $userId, int $adminId, int $photoId, string $revision): ?PhotoApprovalRun
    {
        return DB::transaction(function () use ($userId, $adminId, $photoId, $revision) {
            abort_if(PhotoApprovalRun::where('active_user_id', $userId)->exists(), 409, 'A review is already in progress.');
            $snapshot = $this->snapshot($userId, $photoId, $revision);

            // A confirmation may have raced the snapshot. Use a current read after taking the lock.
            $owner = $this->lockOwner($userId);
            $this->ensureIdle($userId);
            PhotoApprovalRun::where('user_id', $userId)->where('admin_id', $adminId)->where('state', 'preview')->delete();
            if (! $snapshot) {
                return null;
            }

            $run = PhotoApprovalRun::create([
                'user_id' => $userId, 'admin_id' => $adminId, 'photo_id' => $photoId,
                'was_trusted' => ! $owner->verification_required, 'total' => count($snapshot),
                'expires_at' => now()->addMinutes(10),
            ]);
            foreach (array_chunk($snapshot, 500, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $id => $digest) {
                    $rows[] = ['run_id' => $run->id, 'photo_id' => $id, 'revision' => $digest];
                }
                DB::table('photo_approval_items')->insert($rows);
            }

            return $run->refresh();
        }, 3);
    }

    public function confirm(int $userId, int $adminId, int $run, int $photoId): PhotoApprovalRun
    {
        return DB::transaction(function () use ($userId, $adminId, $run, $photoId) {
            $owner = $this->lockOwner($userId);
            $batch = PhotoApprovalRun::where('user_id', $owner->id)->where('admin_id', $adminId)
                ->lockForUpdate()->findOrFail($run);
            abort_unless($batch->photo_id === $photoId, 409, 'Photo does not match preview.');
            if ($batch->state !== 'preview') {
                return $batch;
            }
            abort_if($batch->expires_at->isPast() || $batch->was_trusted !== ! $owner->verification_required,
                409, 'Preview expired or trust changed. Review the contributor again.');
            $this->ensureIdle($userId);

            $batch->update(['state' => 'running', 'active_user_id' => $owner->id, 'version' => 1]);
            PhotoApprovalRun::where('user_id', $owner->id)->where('state', 'preview')->delete();
            $batch->audit('confirmed');
            DB::afterCommit(fn () => $batch->dispatchPending());

            return $batch;
        }, 3);
    }

    public function resume(int $userId, int $adminId, int $run): PhotoApprovalRun
    {
        return DB::transaction(function () use ($userId, $adminId, $run) {
            $owner = $this->lockOwner($userId);
            $batch = PhotoApprovalRun::where('user_id', $userId)->lockForUpdate()->findOrFail($run);
            abort_unless($batch->state === 'paused', 409, 'This review is not paused.');
            abort_unless($batch->admin_id === $adminId, 403, 'Only the original reviewer can resume.');
            abort_if($batch->expectsTrust() !== ! $owner->verification_required,
                409, 'Trust changed. Resuming cannot override the current decision.');

            $batch->update(['state' => 'running', 'pause_reason' => null, 'version' => $batch->version + 1]);
            $batch->audit('resumed');
            DB::afterCommit(fn () => $batch->dispatchPending());

            return $batch;
        });
    }

    // An authorized reviewer can release a paused run without restoring revoked privileges or trust.
    public function finish(int $userId, int $adminId, int $run): PhotoApprovalRun
    {
        return DB::transaction(function () use ($userId, $adminId, $run) {
            $batch = PhotoApprovalRun::where('user_id', $userId)->lockForUpdate()->findOrFail($run);
            abort_unless($batch->state === 'paused', 409, 'This review is not paused.');
            $batch->skipped += DB::table('photo_approval_items')->where('run_id', $batch->id)
                ->whereNull('outcome')->update(['outcome' => 'skipped']);
            $batch->complete();
            $batch->save();
            $batch->audit('finished_early', $adminId);
            DB::afterCommit(fn () => $batch->dispatchPending());

            return $batch;
        });
    }

    public function retryMail(int $userId, int $adminId, int $run): PhotoApprovalRun
    {
        return DB::transaction(function () use ($userId, $adminId, $run) {
            $batch = PhotoApprovalRun::where('user_id', $userId)->lockForUpdate()->findOrFail($run);
            abort_unless($batch->state === 'completed' && $batch->mail_status === 'failed', 409);
            $batch->update(['mail_status' => 'queued']);
            $batch->audit('retry_mail', $adminId);
            DB::afterCommit(fn () => $batch->dispatchPending());

            return $batch;
        });
    }
}
