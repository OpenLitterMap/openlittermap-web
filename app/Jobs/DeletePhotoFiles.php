<?php

namespace App\Jobs;

use App\Actions\Photos\DeletePhotoAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A storage retry must not reload the deleted photo or touch its metrics. */
class DeletePhotoFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;
    public array $backoff = [30, 120, 600];

    public function __construct(public ?string $filename, public ?string $preview) {}

    public function handle(DeletePhotoAction $delete): void
    {
        $delete->deleteFiles($this->filename, $this->preview);
    }
}
