<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PhotoApprovalsCompleted extends Mailable
{
    public function __construct(
        public string $name,
        public int $approved,
        public bool $newlyTrusted,
        public int $runId,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->newlyTrusted
                ? 'Your OpenLitterMap account has been updated'
                : 'Your OpenLitterMap data points have been approved',
            metadata: ['approval_run' => (string) $this->runId],
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.photo-approvals-completed');
    }
}
