<?php

namespace App\Http\Controllers\Clusters;

use App\Http\Controllers\Controller;
use App\Http\Requests\Points\ClusterRequest;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\PublicClusters;
use App\Services\Clustering\MapYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;

class ClusterController extends Controller
{
    public function index(ClusterRequest $request, ClusteringService $grid, PublicClusters $clusters): JsonResponse
    {
        $zoom = $grid->clusterLevel($request->float('zoom'));
        $box = $request->input('bbox') ?? [];
        if (! $request->has('bbox') && $request->filled(['lat', 'lon'])) {
            $size = 180 / pow(2, $zoom / 2);
            $box = [
                $request->lon - $size, $request->lat - $size,
                $request->lon + $size, $request->lat + $size,
            ];
        }

        $snapshot = $clusters->snapshot($zoom, $box, year: (int) $request->validated('year', 0));
        $response = JsonResponse::fromJsonString($snapshot['json'])
            ->header('Cache-Control', 'public, no-cache')
            ->header('X-Cluster-Zoom', $zoom);
        $response->setEtag($snapshot['etag']);
        $response->isNotModified($request);

        return $response;
    }

    /** Worldwide totals at one uncapped level. Empty years are selectable. */
    public function years(): JsonResponse
    {
        abort_unless(MapYear::visible(), 404);
        $totals = DB::table('clusters')->where('team_id', 0)->where('zoom', 0)
            ->where('tile_key', config('clustering.global_tile_key'))
            ->whereBetween('year', [MapYear::FIRST, MapYear::current()])
            ->selectRaw('year, SUM(point_count) AS photos')->groupBy('year')->pluck('photos', 'year');
        $years = [];
        foreach (range(MapYear::FIRST, MapYear::current()) as $year) {
            $years[] = ['year' => $year, 'photos' => (int) ($totals[$year] ?? 0)];
        }

        return response()->json($years)->header('Cache-Control', 'no-store');
    }

    public function zoomLevels()
    {
        return response()->json([
            'zoom_levels' => config('clustering.zoom_levels.all', []),
            'global_zooms' => config('clustering.zoom_levels.global', []),
            'tile_zooms' => config('clustering.zoom_levels.tile', []),
        ]);
    }
}
