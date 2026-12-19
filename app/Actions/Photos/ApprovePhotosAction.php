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
                $tile = $photo->tile_key ?? $this->clustering->computeTileKey($photo->lat, $photo->lon);
                if ($tile !== null) {
                    $tiles[$tile] = true;
                }
                // All photos with an existing key can share an update, even across tiles.
                $byTile[$photo->tile_key === null && $tile !== null ? $tile : 'unchanged'][] = $photo->id;
            }

            foreach ($byTile as $tile => $ids) {
                $changes = ['verified' => VerificationStatus::ADMIN_APPROVED->value] + $attributes;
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
