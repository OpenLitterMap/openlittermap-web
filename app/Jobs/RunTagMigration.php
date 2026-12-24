<?php

namespace App\Jobs;

use App\Models\TagMigrationRun;
use App\Models\Users\User;
use App\Services\Admin\TagMigrationService;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class RunTagMigration implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT = 7200;
    public const CONFIRM_MINUTES = 10;
    public int $tries = 1;
    public int $timeout = self::TIMEOUT;
    public bool $failOnTimeout = true;

    public function __construct(public string $runId)
    {
        $this->onConnection('tag-migrations')->onQueue('tag-migrations');
    }

    public function handle(TagMigrationService $service, AdminTwoFactor $auth): void
    {
        $claimed = TagMigrationRun::whereKey($this->runId)->where('state', 'queued')
            ->where('active', true)->update(['state' => 'running']);
        if (! $claimed) {
            return;
        }

        $run = TagMigrationRun::findOrFail($this->runId);
        $admin = User::find($run->admin_id);
        if (! $service->enabled() || ! $admin?->hasRole('superadmin') || ($auth->enforced() && ! $auth->isEnrolled($admin))) {
            $run->finish('failed', 'Web migration permission is no longer available.');

            return;
        }
        if ($run->created_at->addMinutes(self::CONFIRM_MINUTES)->isPast()) {
            $run->finish('failed', 'The queue wait exceeded ten minutes. Preview again.');

            return;
        }

        try {
            $service->execute($run);
        } catch (HttpException $error) {
            $run->finish('failed', $error->getMessage());
        }
    }

    public function failed(?Throwable $error): void
    {
        TagMigrationRun::find($this->runId)?->finish('failed', 'Worker failed. Inspect the logs and any committed batches before resuming.');
    }
}
