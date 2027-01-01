<?php

namespace App\Observers;

use App\Enums\VerificationStatus;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Services\Clustering\ClusteringService;
use App\Services\Points\PublicMapCache;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PhotoObserver
{
    private const array LOCATION_COLUMNS = ['country_id', 'state_id', 'city_id'];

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
        $moved = $photo->wasChanged(['lat', 'lon']);
        $removed = $photo->wasChanged('is_public') && ! $photo->is_public;
        $changedYear = $photo->wasChanged('datetime')
            && substr((string) $photo->getRawOriginal('datetime'), 0, 4) !== substr((string) $photo->getAttributes()['datetime'], 0, 4);
        $withdrawn = $removed || (($moved || $changedYear) && $photo->getOriginal('is_public'));
        $previous = $photo->getOriginal('verified');
        if (is_int($previous) || is_string($previous)) {
            $previous = VerificationStatus::tryFrom((int) $previous);
        }
        $lostVerification = $photo->wasChanged('verified')
            && ($previous?->isPublicReady() ?? false)
            && ! ($photo->verified?->isPublicReady() ?? false);

        try {
            if ($changedYear || $photo->wasChanged(['lat', 'lon', 'tile_key', 'is_public'])) {
                $tiles = [];
                if ($photo->getOriginal('is_public') && $photo->getOriginal('tile_key') !== null) {
                    $tiles[] = $photo->getOriginal('tile_key');
                }
                if ($photo->is_public && $photo->tile_key !== null) {
                    $tiles[] = $photo->tile_key;
                }
                $this->clustering->markTilesDirty($tiles);
            }

            if ($withdrawn) {
                $this->repairWithdrawal($photo->getRawOriginal());
            }
        } finally {
            // An autocommit save is durable even if the derived cluster write failed.
            // Inside a transaction Laravel discards this callback on rollback.
            $relocated = $photo->wasChanged(self::LOCATION_COLUMNS) && $photo->getOriginal('is_public');
            if ($withdrawn || $lostVerification || $relocated) {
                $locations = [Arr::only($photo->getRawOriginal(), self::LOCATION_COLUMNS)];
                if ($relocated && $photo->is_public) {
                    $locations[] = $photo->only(self::LOCATION_COLUMNS);
                }
                DB::afterCommit(fn () => PublicMapCache::invalidate($locations));
            }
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
            try {
                $this->repairWithdrawal($photo->getAttributes());
            } finally {
                $location = $photo->only(self::LOCATION_COLUMNS);
                DB::afterCommit(fn () => PublicMapCache::invalidate([$location]));
            }
        }
    }

    private function repairWithdrawal(array $location): void
    {
        try {
            $this->clustering->refreshWithdrawnLocations([$location]);
        } catch (\Throwable $error) {
            // A rolled-back withdrawal must not poison the queue. An autocommit
            // withdrawal must stop the worker from publishing the suspect tile.
            if (isset($location['tile_key'])) {
                DB::afterCommit(fn () => $this->clustering->markTileDirty($location['tile_key'], true));
            }
            throw $error;
        }
    }
}
