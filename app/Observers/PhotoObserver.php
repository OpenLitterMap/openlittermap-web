<?php

namespace App\Observers;

use App\Enums\VerificationStatus;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Services\Clustering\ClusteringService;
use App\Services\Points\PublicMapCache;
use Illuminate\Support\Facades\DB;

class PhotoObserver
{
    private ClusteringService $clustering;

    public function __construct(ClusteringService $clustering)
    {
        $this->clustering = $clustering;
    }

    /**
     * When a photo is created, check if it belongs to a school team.
     * If so, mark it as private until the teacher approves.
     */
    public function creating(Photo $photo): void
    {
        if (! $photo->team_id) {
            return;
        }

        $team = Team::find($photo->team_id);

        if ($team && $team->isSchool()) {
            $photo->is_public = false;
        }
    }

    public function saving(Photo $photo): void
    {
        if ($photo->isDirty('verified')) {
            $approved = $photo->verified?->isPublicReady() ?? false;
            if (! $approved) {
                $photo->approved_at = null;
            } elseif (! $photo->getOriginal('verified')?->isPublicReady()) {
                $photo->approved_at = now();
            }
        }

        if ($photo->lat === null || $photo->lon === null) {
            return;
        }

        if ($photo->tile_key === null || $photo->isDirty(['lat', 'lon'])) {
            $photo->tile_key = $this->clustering->computeTileKey((float) $photo->lat, (float) $photo->lon);
        }
    }

    /**
     * A public upload joins its tile at once, whatever its verification.
     */
    public function created(Photo $photo): void
    {
        if ($photo->is_public && $photo->tile_key !== null) {
            $this->clustering->markTileDirty($photo->tile_key);
        }
    }

    public function saved(Photo $photo): void
    {
        $this->invalidateWhenWithdrawn($photo);

        if (! $photo->wasChanged(['lat', 'lon', 'tile_key', 'is_public'])) {
            return;
        }

        $tiles = [];
        $previousTile = $photo->getOriginal('tile_key');
        if ($previousTile !== null && $photo->getOriginal('is_public')) {
            $tiles[] = $previousTile;
        }
        if ($photo->is_public && $photo->tile_key !== null) {
            $tiles[] = $photo->tile_key;
        }

        $this->clustering->markTilesDirty($tiles);
    }

    /**
     * A photo made private, or stripped of verification, must leave cached public responses.
     */
    private function invalidateWhenWithdrawn(Photo $photo): void
    {
        $madePrivate = $photo->wasChanged('is_public') && ! $photo->is_public;

        $previous = $photo->getOriginal('verified');
        if (is_int($previous) || is_string($previous)) {
            $previous = VerificationStatus::tryFrom((int) $previous);
        }
        $lostVerification = $photo->wasChanged('verified')
            && ($previous?->isPublicReady() ?? false)
            && ! ($photo->verified?->isPublicReady() ?? false);

        if ($madePrivate || $lostVerification) {
            DB::afterCommit(fn () => PublicMapCache::invalidate());
        }
    }

    /**
     * Handle the Photo "deleting" event.
     * Mark tile dirty before delete
     */
    public function deleting(Photo $photo): void
    {
        if ($photo->is_public && $photo->tile_key !== null) {
            $this->clustering->markTileDirty($photo->tile_key);
        }
    }

    /**
     * The row is gone, so no concurrent request can cache it under the new generation.
     */
    public function deleted(Photo $photo): void
    {
        if ($photo->is_public) {
            DB::afterCommit(fn () => PublicMapCache::invalidate());
        }
    }
}
