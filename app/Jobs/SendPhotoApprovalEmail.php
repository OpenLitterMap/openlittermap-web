<?php

namespace App\Jobs;

use App\Mail\PhotoApprovalsCompleted;
use App\Models\EmailSuppression;
use App\Models\PhotoApprovalRun;
use App\Support\EmailAddress;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

class SendPhotoApprovalEmail implements ShouldQueue
{
    use Queueable;

    public int $timeout = 45;
    public int $tries = 3;
    public array $backoff = [10, 30];

    public function __construct(public int $runId) {}

    public function handle(): void
    {
        $run = PhotoApprovalRun::where('state', 'completed')->where('mail_status', 'queued')->find($this->runId);
        if (! $run) {
            return;
        }

        $contributor = DB::table('users')->find($run->user_id);
        $email = EmailAddress::normalize((string) ($contributor->email ?? ''));
        $claim = PhotoApprovalRun::whereKey($run->id)->where('mail_status', 'queued');
        if (! $run->approved || ! EmailAddress::isSendable($email) || EmailSuppression::where('email', $email)->exists()) {
            $claim->update(['mail_status' => 'skipped']);
            return;
        }

        $ownerEmail = EmailAddress::normalize((string) config('mail.owner_email'));
        $copyOwner = $ownerEmail !== $email && EmailAddress::isSendable($ownerEmail)
            && ! EmailSuppression::where('email', $ownerEmail)->exists();

        // Claim before the transport call. A crash or lost response must never cause a blind resend.
        if (! $claim->update(['mail_status' => 'sending'])) {
            return;
        }
        try {
            $message = new PhotoApprovalsCompleted(
                trim((string) $contributor->name), $run->approved,
                $run->granted_trust && ! $contributor->verification_required, $run->id,
            );
            if ($copyOwner) {
                $message->cc($ownerEmail);
            }
            Mail::to($email)->send($message);
            $status = 'accepted';
        } catch (Throwable $e) {
            // Only explicit SMTP/SES rejections are safe for a separate, manual retry.
            $aws = $e->getPrevious();
            $rejected = ($e instanceof UnexpectedResponseException && $e->getCode() >= 400 && $e->getCode() < 600)
                || ($aws instanceof AwsException && $aws->getStatusCode() >= 400 && $aws->getStatusCode() < 500);
            $status = $rejected ? 'failed' : 'unknown';
            report($e);
        }
        $run->update(['mail_status' => $status]);
    }

    public function failed(?Throwable $error): void
    {
        PhotoApprovalRun::whereKey($this->runId)->where('mail_status', 'queued')->update(['mail_status' => 'failed']);
    }
}
