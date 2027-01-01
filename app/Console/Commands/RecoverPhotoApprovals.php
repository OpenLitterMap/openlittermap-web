<?php

namespace App\Console\Commands;

use App\Models\PhotoApprovalRun;
use Illuminate\Console\Command;

class RecoverPhotoApprovals extends Command
{
    protected $signature = 'photos:recover-approvals';
    protected $description = 'Expire unused previews and recover stalled photo reviews and pending notifications';

    public function handle(): void
    {
        PhotoApprovalRun::where('state', 'preview')->where('expires_at', '<=', now())->delete();
        $stale = now()->subMinutes(3);
        PhotoApprovalRun::where('mail_status', 'sending')->where('updated_at', '<', $stale)
            ->update(['mail_status' => 'unknown']);
        PhotoApprovalRun::where('updated_at', '<', $stale)
            ->where(fn ($query) => $query->where('state', 'running')->orWhere('sync_xp', true)
                ->orWhere('mail_status', 'queued')
                ->orWhere(fn ($q) => $q->where('state', 'completed')->where('metrics_changed', true)))
            ->eachById(function (PhotoApprovalRun $run) use ($stale): void {
                // Claim one recovery window, unless a worker has already advanced the run.
                if (PhotoApprovalRun::whereKey($run->id)->where('version', $run->version)
                    ->where('updated_at', '<', $stale)->update(['updated_at' => now()])) {
                    $run->dispatchPending();
                }
            });
    }
}
