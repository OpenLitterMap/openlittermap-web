<?php

namespace App\Models;

use App\Jobs\EvaluateUserAchievements;
use App\Jobs\ProcessPhotoApprovals;
use App\Jobs\SendPhotoApprovalEmail;
use App\Services\Redis\RedisKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class PhotoApprovalRun extends Model
{
    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'was_trusted' => 'boolean',
        'sync_xp' => 'boolean',
        'metrics_changed' => 'boolean',
    ];

    public function getGrantedTrustAttribute(): bool
    {
        return ! $this->was_trusted && $this->approved > 0;
    }

    public function expectsTrust(): bool
    {
        return $this->was_trusted || $this->approved > 0;
    }

    public function status(): array
    {
        return $this->only([
            'id', 'user_id', 'admin_id', 'photo_id', 'state', 'total', 'approved', 'skipped',
            'was_trusted', 'granted_trust', 'pause_reason', 'mail_status',
        ]);
    }

    public function audit(string $action, ?int $actor = null): void
    {
        AdminActionLog::record('photo_approval.'.$action, $this->user_id, [
            'run_id' => $this->id, 'approved' => $this->approved, 'skipped' => $this->skipped,
            'xp' => $this->approved, 'granted_trust' => $this->granted_trust, 'reason' => $this->pause_reason,
        ], $actor ?? $this->admin_id);
    }

    public function complete(): void
    {
        $this->state = 'completed';
        $this->active_user_id = null;
        $this->mail_status = $this->approved ? 'queued' : 'skipped';
    }

    public function pause(string $reason): void
    {
        $this->update(['state' => 'paused', 'pause_reason' => $reason]);
        $this->audit('paused');
    }

    // Called after commit, also by the scheduler if the worker died before dispatch.
    public function dispatchPending(): void
    {
        if ($this->sync_xp) {
            DB::transaction(function () {
                $xp = DB::table('users')->where('id', $this->admin_id)->lockForUpdate()->value('xp');
                if ($xp !== null) {
                    // Absolute scores make a retry safe even after a partial Redis write.
                    Redis::zadd(RedisKeys::xpRanking(RedisKeys::global()), $xp, (string) $this->admin_id);
                    Redis::hset(RedisKeys::stats(RedisKeys::user($this->admin_id)), 'xp', $xp);
                }
                self::whereKey($this->id)->where('version', $this->version)->update(['sync_xp' => false]);
            });
        }
        if ($this->state === 'completed' && $this->metrics_changed) {
            DB::transaction(function () {
                $run = self::whereKey($this->id)->where('metrics_changed', true)->lockForUpdate()->first();
                if ($run) {
                    EvaluateUserAchievements::dispatch($run->user_id);
                    $run->update(['metrics_changed' => false]);
                }
            });
        }
        if ($this->state === 'running') {
            ProcessPhotoApprovals::dispatch($this->id, $this->version);
        } elseif ($this->mail_status === 'queued') {
            SendPhotoApprovalEmail::dispatch($this->id);
        }
    }
}
