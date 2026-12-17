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
        PhotoApprovalRun::where('mail_status', 'sending')->where('updated_at', '<', now()->subMinutes(3))
            ->update(['mail_status' => 'unknown']);
        PhotoApprovalRun::where('updated_at', '<', now()->subMinutes(3))
            ->where(fn ($query) => $query->where('state', 'running')->orWhere('sync_xp', true)
                ->orWhere('mail_status', 'queued')
                ->orWhere(fn ($q) => $q->where('state', 'completed')->where('metrics_changed', true)))
            ->eachById(fn (PhotoApprovalRun $run) => $run->dispatchPending());
    }
}
