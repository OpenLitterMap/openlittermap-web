<?php

namespace App\Actions\Photos;

use App\Enums\VerificationStatus;
use App\Models\Photo;
use App\Services\Clustering\ClusteringService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ApprovePhotosAction
{
    public function __construct(private ClusteringService $clustering) {}

    /**
     * Callers supply the admin or teacher eligibility scope. Return only rows this
     * transaction published so events, rewards and notifications use the same set.
     *
     * @param  Builder<Photo>  $eligible
     * @param  null|callable(Photo):bool  $matches
     * @return Collection<int, Photo>
     */
    public function run(Builder $eligible, array $attributes = [], ?callable $matches = null): Collection
    {
        return DB::transaction(function () use ($eligible, $attributes, $matches) {
            $photos = (clone $eligible)->orderBy('id')->lockForUpdate()->get();
            if ($matches) {
                $photos = $photos->filter($matches);
            }

            $tiles = [];
            $byTile = [];
            foreach ($photos as $photo) {
                // Recompute so a photo moved while unapproved does not keep its previous tile.
                $tile = $this->clustering->computeTileKey($photo->lat, $photo->lon) ?? $photo->tile_key;
                $publishes = ($attributes['is_public'] ?? false) === true;
                if ($tile !== null && ($publishes || $tile != $photo->tile_key)) {
                    $tiles[$tile] = true;
                }
                // All photos with a correct key can share an update, even across tiles.
                $byTile[$tile != $photo->tile_key ? $tile : 'unchanged'][] = $photo->id;
            }

            foreach ($byTile as $tile => $ids) {
                // Query updates bypass PhotoObserver.
                $changes = [
                    'verified' => VerificationStatus::ADMIN_APPROVED->value,
                    'approved_at' => $attributes['team_approved_at'] ?? now(),
                ] + $attributes;
                if ($tile !== 'unchanged') {
                    $changes['tile_key'] = $tile;
                }
                $count = (clone $eligible)->whereKey($ids)->update($changes);
                if ($count !== count($ids)) {
                    throw new LogicException('Approval eligibility changed while the photos were locked.');
                }
            }

            $this->clustering->markTilesDirty(array_keys($tiles));

            return $photos;
        }, 3);
    }
}
