<?php

namespace App\Http\Controllers\Clusters;

use App\Http\Controllers\Controller;
use App\Http\Requests\Points\ClusterRequest;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\PublicClusters;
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

        $snapshot = $clusters->snapshot($zoom, $box);
        $response = JsonResponse::fromJsonString($snapshot['json'])
            ->header('Cache-Control', 'public, no-cache')
            ->header('X-Cluster-Zoom', $zoom);
        $response->setEtag($snapshot['etag']);
        $response->isNotModified($request);

        return $response;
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
