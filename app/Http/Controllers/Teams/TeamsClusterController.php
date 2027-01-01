<?php

namespace App\Http\Controllers\Teams;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Http\Requests\Points\ClusterRequest;
use App\Services\Clustering\ClusteringService;
use App\Traits\GeoJson\CreateGeoJsonPoints;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeamsClusterController extends Controller
{
    use CreateGeoJsonPoints;

    /**
     * GET /api/teams/clusters/{team}
     *
     * Returns GeoJSON FeatureCollection of clusters for a team.
     * Uses the same bbox-based approach as ClusterController.
     */
    public function clusters(ClusterRequest $request, int $team, ClusteringService $grid): array
    {
        $level = $grid->clusterLevel($request->float('zoom'));
        $bounds = $grid->bounds($request->input('bbox') ?? []);
        $rows = $grid->visibleCells($level, $bounds, $team);

        return $this->createGeoJsonPoints('team-clusters', $rows, true);
    }

    /**
     * GET /api/teams/points/{team}
     *
     * Returns individual photo points at deep zoom levels.
     * Uses lat/lon bounding box filtering.
     */
    public function points(Request $request, int $team): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isMemberOfTeam($team)) {
            abort(403, 'Not a member of this team.');
        }

        $query = Photo::query()
            ->select(
                'id',
                'verified',
                'user_id',
                'team_id',
                'map_identity_hidden',
                'summary',
                'filename',
                'lat',
                'lon',
                'remaining',
                'datetime'
            )
            ->with([
                'user:id,name,username,show_username_maps,show_name_maps,settings',
                'user.team:is_trusted',
                'team:id,name,safeguarding',
                'customTags:photo_id,tag',
            ])
            ->whereTeamId($team);

        // Bounding box filter using lat/lon
        if ($request->bbox && is_array($request->bbox)) {
            $bbox = $request->bbox;
            $west = (float) ($bbox['left'] ?? $bbox[0] ?? -180);
            $south = (float) ($bbox['bottom'] ?? $bbox[1] ?? -90);
            $east = (float) ($bbox['right'] ?? $bbox[2] ?? 180);
            $north = (float) ($bbox['top'] ?? $bbox[3] ?? 90);

            $query->whereBetween('lat', [$south, $north]);

            if ($west > $east) {
                // Crosses dateline
                $query->where(function ($q) use ($west, $east): void {
                    $q->where('lon', '>=', $west)->orWhere('lon', '<=', $east);
                });
            } else {
                $query->whereBetween('lon', [$west, $east]);
            }
        }

        $photos = $query->limit(5000)->get();

        return $this->photosToGeojson($photos);
    }

    /**
     * Convert photos to a GeoJSON FeatureCollection for map rendering.
     */
    private function photosToGeojson($photos): array
    {
        $features = $photos->map(function (Photo $photo) {
            $user = $photo->hidesMapIdentity() ? null : $photo->user;
            $name = $user?->show_name_maps ? $user->name : null;
            $username = $user?->show_username_maps ? $user->username : null;
            $team = $photo->team ? $photo->team->name : null;
            $filename = ($photo->user?->is_trusted || $photo->verified->value >= VerificationStatus::ADMIN_APPROVED->value)
                ? $photo->filename
                : '/assets/images/waiting.png';
            $summary = $photo->verified->value >= VerificationStatus::ADMIN_APPROVED->value ? $photo->summary : null;

            return [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$photo->lat, $photo->lon],
                ],
                'properties' => [
                    'photo_id' => $photo->id,
                    'summary' => $summary,
                    'filename' => $filename,
                    'datetime' => $photo->datetime,
                    'cluster' => false,
                    'verified' => $photo->verified,
                    'name' => $name,
                    'username' => $username,
                    'team' => $team,
                    'picked_up' => $photo->picked_up,
                    'social' => $user?->social_links,
                    'custom_tags' => $photo->customTags->pluck('tag'),
                ],
            ];
        })->toArray();

        return [
            'type' => 'FeatureCollection',
            'features' => $features,
        ];
    }
}
