<?php

namespace App\Services\Points;

use App\Services\Clustering\MapYear;
use App\Http\Requests\Points\MapSummaryRequest;
use App\Models\Photo;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\PublicClusters;
use Illuminate\Database\Eloquent\Builder;

/** Local experiment. Only aggregate counts leave the server. */
class MapSummary
{
    private const EMPTY = ['photos' => 0, 'brands' => 0, 'people' => 0, 'teams' => 0];

    public function __construct(private ClusteringService $grid, private PublicClusters $clusters) {}

    public function points(Builder $photos): array
    {
        // Count all matching points, including those beyond the display cap.
        $members = (clone $photos)->toBase()->selectRaw('
            COUNT(*) AS photos, COUNT(DISTINCT photos.user_id) AS people,
            COUNT(DISTINCT photos.team_id) AS teams
        ')->first();

        return [
            'photos' => (int) $members->photos,
            'brands' => $this->brands($photos)->distinct()->count('brandslist.id'),
            'people' => (int) $members->people,
            'teams' => (int) $members->teams,
        ];
    }

    private function brands(Builder $photos): Builder
    {
        return $photos->publicReady()
            ->join('photo_tags as tags', 'tags.photo_id', '=', 'photos.id')
            ->join('photo_tag_extra_tags as extras', 'extras.photo_tag_id', '=', 'tags.id')
            ->where('extras.tag_type', 'brand')
            ->join('brandslist', 'brandslist.id', '=', 'extras.tag_type_id');
    }

    public function clusters(MapSummaryRequest $request): array
    {
        $level = $this->grid->clusterLevel($request->integer('zoom'));
        $global = in_array($level, config('clustering.zoom_levels.global'), true);
        $generation = PublicMapCache::clusterVersion();
        $year = (int) $request->validated('year', 0);
        $cells = $this->clusters->summaryCells($level, $request->validated('bbox'), $generation, $year);
        if ($cells->isEmpty()) {
            return self::EMPTY;
        }

        $tiles = $global ? [] : $cells->pluck('tile_key')->unique()->sort()->values()->all();
        $grid = $this->grid->summaryGrid($level);
        $scope = $grid['scope'].":year:$year".($tiles ? ':'.md5(implode(',', $tiles)) : '');
        $index = PublicMapCache::summary($scope, fn () => $this->index($grid, $tiles, $year), generation: $generation);

        $selected = [];
        foreach ($cells as $cell) {
            $selected["{$cell->tile_key}:{$cell->cell_x}:{$cell->cell_y}"] = true;
        }

        $photos = 0;
        $sets = ['brands' => [], 'people' => [], 'teams' => []];
        foreach ($index as $id => $cellSets) {
            if ($grid['group'] > 1) {
                [$tile, $x, $y] = explode(':', $id);
                $id = $tile.':'.intdiv((int) $x, $grid['group']).':'.intdiv((int) $y, $grid['group']);
            }
            if (!isset($selected[$id])) {
                continue;
            }
            $photos += $cellSets['photos'] ?? 0;
            foreach (['brands', 'people', 'teams'] as $metric) {
                $sets[$metric] += $cellSets[$metric] ?? [];
            }
        }

        return ['photos' => $photos] + array_map('count', $sets);
    }

    /** Reuse one world level across pans. At higher zoom restrict work to the selected tiles. */
    private function index(array $grid, array $tiles, int $year): array
    {
        $photos = Photo::query()->public()->selectRaw($grid['sql'], $grid['bindings']);
        if ($year) {
            MapYear::filter($photos, $year);
        }
        if ($tiles) {
            $photos->whereIntegerInRaw('photos.tile_key', $tiles);
        }

        $index = [];
        $members = (clone $photos)->selectRaw('photos.user_id, photos.team_id, COUNT(*) AS photos')
            ->groupBy('cell', 'photos.user_id', 'photos.team_id')->toBase()->get();
        foreach ($members as $row) {
            $index[$row->cell]['photos'] = ($index[$row->cell]['photos'] ?? 0) + $row->photos;
            if ($row->user_id !== null) {
                $index[$row->cell]['people'][$row->user_id] = true;
            }
            if ($row->team_id !== null) {
                $index[$row->cell]['teams'][$row->team_id] = true;
            }
        }

        $brands = $this->brands($photos)->addSelect('brandslist.id')->distinct()->toBase()->get();
        foreach ($brands as $row) {
            $index[$row->cell]['brands'][$row->id] = true;
        }

        return $index;
    }
}
