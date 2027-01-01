<?php

namespace App\Actions\Photos;

use App\Jobs\DeletePhotoFiles;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class DeletePhotoAction
{
    /** The caller locks the photo and checks permissions inside a transaction. */
    public function deleteLocked(Photo $photo): void
    {
        if ($photo->processed_at !== null) {
            app(MetricsService::class)->deletePhoto($photo);
        }

        abort_unless($photo->forceDelete(), 409, 'Photo could not be deleted.');

        $filename = $photo->filename;
        $preview = $photo->five_hundred_square_filepath;
        DB::afterCommit(function () use ($filename, $preview): void {
            try {
                $this->deleteFiles($filename, $preview);
            } catch (Throwable $error) {
                report($error);
                DeletePhotoFiles::dispatch($filename, $preview);
            }
        });
    }

    public function deleteFiles(?string $filename, ?string $preview): void
    {
        if ($filename) {
            $this->deletePhoto($filename, 's3');
        }

        if ($preview) {
            $this->deletePhoto($preview, 'bbox');
        }
    }

    /**
     * Delete a photo from a specified disk
     */
    protected function deletePhoto(string $filename, string $disk): void
    {
        // Use a placeholder to avoid AWS SDK crash on empty key with url('')
        $baseUrl = str_replace('__placeholder__', '', Storage::disk($disk)->url('__placeholder__'));

        if (str_starts_with($filename, $baseUrl)) {
            // Full URL matching this disk — strip the base to get the S3 key
            $path = substr($filename, strlen($baseUrl));
        } elseif (! str_starts_with($filename, 'http://') && ! str_starts_with($filename, 'https://')) {
            // Relative path (no URL prefix) — use as-is
            $path = $filename;
        } else {
            // Full URL belonging to a different host (e.g., production S3 on local dev) — skip
            return;
        }

        if ($path === '' || $path === false) {
            return;
        }

        $storage = Storage::disk($disk);
        if ($storage->exists($path) && ! $storage->delete($path)) {
            throw new RuntimeException("Could not remove photo from {$disk}.");
        }
    }
}
