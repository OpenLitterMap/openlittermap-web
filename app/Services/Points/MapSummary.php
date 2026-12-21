<?php

namespace App\Services\Points;

use App\Models\Photo;
use App\Services\Clustering\ClusteringService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Local experiment. Only aggregate counts leave the server. */
class MapSummary
{
    public const CACHE_VERSION = 'v6';

    private const EMPTY = ['brands' => 0, 'people' => 0, 'teams' => 0];

    public function __construct(private ClusteringService $grid) {}

    public function points(Builder $photos): array
    {
        // Count all matching points, including those beyond the display cap.
        $members = (clone $photos)->toBase()->selectRaw('
            COUNT(DISTINCT photos.user_id) AS people,
            COUNT(DISTINCT photos.team_id) AS teams
        ')->first();

        return [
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

    public function clusters(int $zoom, array $box): array
    {
        $level = collect(config('clustering.zoom_levels.all'))->first(fn ($z) => $z >= $zoom);
        // Select whole cells by their displayed centres, including members beyond the viewport edge.
        $cells = DB::table('clusters')->where('zoom', $level)->where('team_id', 0)
            ->whereBetween('lat', [$box['bottom'], $box['top']])
            ->whereBetween('lon', [$box['left'], $box['right']])
            ->orderBy('lat')->orderBy('lon')->limit(config('clustering.max_clusters_per_request'))
            ->get(['tile_key', 'cell_x', 'cell_y']);

        if ($cells->isEmpty()) {
            return self::EMPTY;
        }

        $global = in_array($level, config('clustering.zoom_levels.global'), true);
        $tiles = $global ? [] : $cells->pluck('tile_key')->unique()->sort()->values()->all();
        // The global levels all use whole degrees. One scan of 1° cells serves zooms 2–6.
        $size = $this->grid->gridSizeForZoom($level);
        $shared = $global && $size >= 1 && floor($size) === $size;
        $scope = $shared ? 'world' : $level.':'.md5(implode(',', $tiles));
        $key = 'map:summary:'.self::CACHE_VERSION.':'.PublicMapCache::version().':'.$scope;
        $index = Cache::remember($key, 120, fn () => $this->index($level, $tiles, $shared ? 1 : $size));

        $selected = [];
        foreach ($cells as $cell) {
            $selected["{$cell->tile_key}:{$cell->cell_x}:{$cell->cell_y}"] = true;
        }

        $sets = array_fill_keys(array_keys(self::EMPTY), []);
        foreach ($index as $id => $cellSets) {
            if ($shared) {
                [$tile, $x, $y] = explode(':', $id);
                $id = $tile.':'.intdiv((int) $x, (int) $size).':'.intdiv((int) $y, (int) $size);
            }
            if (!isset($selected[$id])) {
                continue;
            }
            foreach ($cellSets as $metric => $ids) {
                $sets[$metric] += $ids;
            }
        }

        return array_map('count', $sets);
    }

    /** Reuse one world level across pans. At higher zoom restrict work to the selected tiles. */
    private function index(int $level, array $tiles, float $size): array
    {
        $photos = Photo::query()->public();
        if ($tiles) {
            $factor = $this->grid->getCellFactor($level);
            $photos->whereIntegerInRaw('photos.tile_key', $tiles)
                ->selectRaw("CONCAT(tile_key, ':', FLOOR(cell_x / ?), ':', FLOOR(cell_y / ?)) AS cell", [$factor, $factor]);
        } else {
            $photos->selectRaw("CONCAT(?, ':', FLOOR((lon + 180) / ?), ':', FLOOR((lat + 90) / ?)) AS cell",
                [config('clustering.global_tile_key'), $size, $size]);
        }

        $index = [];
        $members = (clone $photos)->addSelect(['photos.user_id', 'photos.team_id'])->distinct()->toBase()->get();
        foreach ($members as $row) {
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
