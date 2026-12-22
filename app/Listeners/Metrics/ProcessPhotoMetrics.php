<?php

namespace App\Listeners\Metrics;

use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessPhotoMetrics implements ShouldQueue
{
    public function __construct(
        private MetricsService $metricsService
    ) {}

    public function handle(TagsVerifiedByAdmin $event): void
    {
        $photo = DB::transaction(function () use ($event) {
            $photo = Photo::lockForUpdate()->find($event->photo_id);
            if (! $photo) {
                Log::warning('ProcessPhotoMetrics: photo not found', [
                    'photo_id' => $event->photo_id,
                    'user_id' => $event->user_id,
                ]);

                return null;
            }

            // A teacher may have revoked approval while this event was queued.
            if (! $photo->is_public && $photo->team?->isSchool()) {
                return null;
            }

            // An admin may have reset the tags and reversed all metrics while this event was queued.
            if ($photo->summary === null && $photo->processed_at === null) {
                return null;
            }

            $this->metricsService->processLockedPhoto($photo);

            return $photo;
        });

        if ($photo) {
            EvaluateUserAchievements::dispatch($photo->user_id);
        }
    }
}
