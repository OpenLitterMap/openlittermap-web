<?php

namespace App\Observers;

use App\Models\Photo;
use App\Models\Teams\Team;
use App\Services\Clustering\ClusteringService;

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

        if (! $photo->verified?->isPublicReady()) {
            return;
        }

        if ($photo->isDirty(['lat', 'lon', 'verified'])) {
            $photo->tile_key = $this->clustering->computeTileKey($photo->lat, $photo->lon);
        }
    }

    public function saved(Photo $photo): void
    {
        if (! $photo->wasChanged(['lat', 'lon', 'verified', 'tile_key', 'is_public'])) {
            return;
        }

        // A move or loss of approval also changes the previous tile.
        $tiles = [];
        $previousTile = $photo->getOriginal('tile_key');
        if ($previousTile !== null && $photo->getOriginal('verified')?->isPublicReady()) {
            $tiles[] = $previousTile;
        }
        if ($photo->verified?->isPublicReady() && $photo->tile_key !== null) {
            $tiles[] = $photo->tile_key;
        }

        $this->clustering->markTilesDirty($tiles);
    }

    /**
     * Handle the Photo "deleting" event.
     * Mark tile dirty before delete
     */
    public function deleting(Photo $photo): void
    {
        if ($photo->verified?->isPublicReady() && $photo->tile_key !== null) {
            $this->clustering->markTileDirty($photo->tile_key);
        }
    }
}
