<?php

namespace App\Services;

use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Models\Users\User;
use App\Services\Tags\ReviewTags;
use Illuminate\Support\Facades\DB;

final class PhotoApprovalService
{
    /** Keep just the saved digests while hashing the backlog, before locking the contributor. */
    private function snapshot(int $userId, int $photoId, string $revision): array
    {
        $snapshot = [];
        Photo::awaitingAdminReview()->where('user_id', $userId)
            ->with(ReviewTags::RELATIONS)
            ->chunkById(250, function ($photos) use ($photoId, $revision, &$snapshot) {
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
            $active = PhotoApprovalRun::where('active_user_id', $userId);
            abort_if((clone $active)->exists(), 409, 'A review is already in progress.');
            $snapshot = $this->snapshot($userId, $photoId, $revision);

            // A confirmation may have raced the snapshot. Use a current read after taking the lock.
            $owner = $this->lockOwner($userId);
            abort_if($active->lockForUpdate()->first(), 409, 'A review is already in progress.');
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
            abort_if(PhotoApprovalRun::where('active_user_id', $owner->id)->exists(), 409, 'Already in progress.');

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
