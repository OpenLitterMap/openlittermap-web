<?php

namespace App\Jobs;

use App\Actions\Photos\ApproveReviewBatch;
use App\Models\AdminActionLog;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Services\Auth\AdminTwoFactor;
use App\Services\Tags\ReviewTags;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessPhotoApprovals implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 45;
    public array $backoff = [10, 30];

    public function __construct(public int $runId, public int $version) {}

    private function pending(): ?PhotoApprovalRun
    {
        return PhotoApprovalRun::where('state', 'running')->where('version', $this->version)
            ->lockForUpdate()->find($this->runId);
    }

    public function handle(ApproveReviewBatch $batch, AdminTwoFactor $auth): void
    {
        DB::transaction(function () use ($batch, $auth): void {
            // A retry or a second worker for a committed batch cannot consume the next batch.
            if (! $run = $this->pending()) {
                return;
            }

            [$admin, $owner] = $batch->lockParticipants($run->admin_id, $run->user_id);

            if (! $admin?->hasRole('superadmin') || ($auth->enforced() && ! $auth->isEnrolled($admin))) {
                $run->pause('authority_revoked');
                return;
            }
            if (! $owner || $run->expectsTrust() !== ! $owner->verification_required) {
                $run->pause('trust_changed');
                return;
            }

            $items = DB::table('photo_approval_items')->where('run_id', $run->id)->whereNull('outcome');
            $revisions = (clone $items)->orderBy('photo_id')->limit(100)->lockForUpdate()->pluck('revision', 'photo_id');
            [$approved, $changed] = $batch->run(
                Photo::awaitingAdminReview()->where('user_id', $owner->id),
                $revisions->all(),
                $admin->id,
                ReviewTags::approvalRevision(...)
            );
            $run->metrics_changed = $run->metrics_changed || $changed;

            $count = count($approved);
            if ($count) {
                if ($owner->verification_required) {
                    $owner->update(['verification_required' => false]);
                    AdminActionLog::record('user.trust_changed', $owner->id, [
                        'trusted' => true, 'run_id' => $run->id,
                    ], $admin->id);
                }
                (clone $items)->whereIn('photo_id', $approved)->update(['outcome' => 'approved']);
                $run->sync_xp = true;
            }

            $skipped = $items->whereIn('photo_id', $revisions->keys())->update(['outcome' => 'skipped']);
            $run->approved += $count;
            $run->skipped += $skipped;
            $run->version++;
            if ($run->approved + $run->skipped === $run->total) {
                $run->complete();
            }
            $run->save();
            $run->audit($run->state === 'completed' ? 'completed' : 'batch');
            DB::afterCommit(fn () => $run->dispatchPending());
        }, 3);
    }

    public function failed(?Throwable $error): void
    {
        DB::transaction(fn () => $this->pending()?->pause('worker_failed'));
    }
}
