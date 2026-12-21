<?php

namespace App\Http\Controllers\User\Photos;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\ListUploadsRequest;
use App\Models\Photo;
use App\Services\Photos\UploadRevision;
use App\Services\Photos\UploadView;
use App\Services\Tags\ReviewTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class UsersUploadsController extends Controller
{
    /**
     * Get user photos with filters
     */
    public function index(ListUploadsRequest $request): JsonResponse
    {
        $user = Auth::user();

        $perPage = max(1, min($request->integer('per_page', 8), 100));
        $base = UploadView::owned($user->id);
        $query = clone $base;
        $this->applyFilters($query, $request);

        // Reuse the aggregate for pagination and the grid. A bare view only
        // needs one account scan, including when opening the tagging backlog.
        $grid = $request->boolean('include_stats');
        $view = $request->input('view', 'all');
        $viewOnly = ! $request->except(['view', 'anchor', 'page', 'per_page', 'include_stats']);
        $all = $viewOnly && $view === 'all';
        $account = $this->counts($base, $grid && $all);
        $stats = $grid ? ($all ? $account : $this->counts($query, true)) : null;
        $total = $stats['totalPhotos'] ?? ($viewOnly ? match ($view) {
            'all' => $account['totalPhotos'],
            'untagged' => $account['leftToTag'],
            'tagged' => $account['totalPhotos'] - $account['leftToTag'],
            default => null,
        } : null);

        $page = max(1, $request->integer('page', 1));
        if ($request->filled('anchor')) {
            $page = UploadView::page($query, $request->integer('anchor'), $perPage, $page);
        }

        $photos = $query
            ->with([
                'team.teamType',
                'countryRelation',
                'stateRelation',
                'cityRelation',
                ...ReviewTags::UPLOAD_RELATIONS,
            ])
            ->orderBy('created_at', 'desc')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page, $total);

        $pending = Photo::awaitingAdminReview()->whereKey($photos->getCollection()->modelKeys())
            ->pluck('id')->flip();

        // Transform the data
        $photos->through(function ($photo) use ($pending, $user) {
            $tags = ReviewTags::forPhoto($photo, upload: true);
            $status = UploadView::status($photo, $pending->has($photo->id));
            $photo->team?->makeHidden('teamType');

            return [
                'status' => $status,
                'approved_at' => $photo->approved_at,
                'review_on_edit' => $status === 'verified' && (bool) $user->verification_required,
                'revision' => UploadRevision::forPhoto($photo, $tags),
                'id' => $photo->id,
                'filename' => $photo->filename,
                'datetime' => $photo->datetime,
                'lat' => $photo->lat,
                'lon' => $photo->lon,
                'model' => $photo->model,
                'picked_up' => $photo->picked_up,
                'verified' => $photo->verified,
                'country' => $photo->countryRelation?->country,
                'state' => $photo->stateRelation?->state,
                'city' => $photo->cityRelation?->city,
                'display_name' => $photo->display_name,
                'team_id' => $photo->team_id,
                'team' => $photo->team,
                'is_public' => (bool) $photo->is_public,
                'team_approved_at' => $photo->team_approved_at,
                'school_team' => $photo->team && $photo->team->isSchool(),
                'created_at' => $photo->created_at,

                'new_tags' => $tags,
                'summary' => $photo->summary,
                'xp' => $photo->xp,
                'total_tags' => $photo->total_tags,
            ];
        });

        return response()->json([
            'photos' => $photos->items(),
            'totalUploads' => $account['totalPhotos'],
            'leftToTag' => $account['leftToTag'],
            ...($grid ? ['stats' => $stats] : []),
            'pagination' => [
                'current_page' => $photos->currentPage(),
                'last_page' => $photos->lastPage(),
                'per_page' => $photos->perPage(),
                'total' => $photos->total(),
            ],
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]
        ]);
    }

    /**
     * Get single photo details
     */
    public function show($photoId): JsonResponse
    {
        $user = Auth::user();

        $photo = Photo::where('user_id', $user->id)
            ->where('id', $photoId)
            ->with([
                'team',
                ...ReviewTags::UPLOAD_RELATIONS,
            ])
            ->firstOrFail();

        return response()->json([
            'photo' => [
                'id' => $photo->id,
                'filename' => $photo->filename,
                'datetime' => $photo->datetime,
                'lat' => $photo->lat,
                'lon' => $photo->lon,
                'model' => $photo->model,
                'picked_up' => $photo->picked_up,
                'display_name' => $photo->display_name,
                'team_id' => $photo->team_id,
                'team' => $photo->team,
                'new_tags' => ReviewTags::forPhoto($photo, upload: true),
                'summary' => $photo->summary,
                'xp' => $photo->xp,
                'total_tags' => $photo->total_tags,
            ],
        ]);
    }

    public function stats(ListUploadsRequest $request): JsonResponse
    {
        $query = UploadView::owned($request->user()->id);
        $this->applyFilters($query, $request);
        return response()->json($this->counts($query, true));
    }

    private function counts(Builder $query, bool $includeTags): array
    {
        $columns = 'COUNT(*) AS total, COUNT(summary) AS tagged';
        $counts = (clone $query)->selectRaw($columns.($includeTags ? ', SUM(total_tags) AS tags' : ''))
            ->toBase()->first();

        $totals = [
            'totalPhotos' => (int) $counts->total,
            'leftToTag' => $counts->total - $counts->tagged,
        ];
        if ($includeTags) {
            $totals['totalTags'] = (int) $counts->tags;
            $totals['taggedPercentage'] = $counts->total ? (int) round($counts->tagged / $counts->total * 100) : 0;
        }

        return $totals;
    }

    /**
     * Get hierarchical location data for the user's photos
     */
    public function locations(): JsonResponse
    {
        $userId = Auth::id();

        $locations = Cache::remember("uploads:{$userId}:locations", 300, function () use ($userId) {
            // Get distinct location combinations directly from DB
            $rows = Photo::where('user_id', $userId)
                ->whereNotNull('country_id')
                ->select('country_id', 'state_id', 'city_id')
                ->distinct()
                ->get();

            // Load location names in bulk (not per-photo)
            $countryIds = $rows->pluck('country_id')->unique()->filter();
            $stateIds = $rows->pluck('state_id')->unique()->filter();
            $cityIds = $rows->pluck('city_id')->unique()->filter();

            $countries = \App\Models\Location\Country::whereIn('id', $countryIds)->pluck('country', 'id');
            $states = \App\Models\Location\State::whereIn('id', $stateIds)->pluck('state', 'id');
            $cities = \App\Models\Location\City::whereIn('id', $cityIds)->pluck('city', 'id');

            // Build tree from distinct combinations
            $tree = [];
            foreach ($rows as $row) {
                $country = $countries[$row->country_id] ?? null;
                $state = $states[$row->state_id] ?? null;
                $city = $cities[$row->city_id] ?? null;

                if (! $country) {
                    continue;
                }

                if (! isset($tree[$country])) {
                    $tree[$country] = [];
                }

                if ($state && ! isset($tree[$country][$state])) {
                    $tree[$country][$state] = [];
                }

                if ($state && $city && ! in_array($city, $tree[$country][$state], true)) {
                    $tree[$country][$state][] = $city;
                }
            }

            $locations = [];
            foreach ($tree as $country => $stateData) {
                $stateList = [];
                foreach ($stateData as $state => $cityList) {
                    $stateList[] = [
                        'state' => $state,
                        'cities' => $cityList,
                    ];
                }
                $locations[] = [
                    'country' => $country,
                    'states' => $stateList,
                ];
            }

            return $locations;
        });

        return response()->json(['locations' => $locations]);
    }

    /**
     * Toggle photo visibility (public/private).
     * School team photos cannot be toggled — managed by team leader.
     */
    public function toggleVisibility(Request $request, Photo $photo): JsonResponse
    {
        $request->validate([
            'is_public' => ['required', 'boolean'],
        ]);

        if ((int) $photo->user_id !== (int) Auth::id()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // School team photos are managed by the team leader
        if ($photo->team_id) {
            $team = \App\Models\Teams\Team::find($photo->team_id);
            if ($team && $team->isSchool()) {
                return response()->json([
                    'message' => 'School team photos are managed by the team leader.',
                ], 403);
            }
        }

        $photo->is_public = $request->boolean('is_public');
        $photo->save();

        return response()->json([
            'success' => true,
            'is_public' => (bool) $photo->is_public,
        ]);
    }

    /**
     * Apply shared filters to a user photos query.
     */
    private function applyFilters(Builder $query, ListUploadsRequest $request): void
    {
        UploadView::apply($query, $request->input('view'));

        if ($request->has('tagged')) {
            $request->boolean('tagged')
                ? $query->whereNotNull('summary')
                : $query->whereNull('summary');
        }

        if ($request->filled('id')) {
            $id = $request->integer('id');
            $operator = $request->input('id_operator', '=');
            if (! in_array($operator, ['=', '>', '<'], true)) {
                $operator = '=';
            }
            $query->where('id', $operator, $id);
        }

        if ($request->filled('tag')) {
            $tag = $request->input('tag');
            $query->whereHas('photoTags.object', function ($q) use ($tag) {
                $q->where('key', 'like', "%{$tag}%");
            });
        }

        if ($request->filled('custom_tag')) {
            $customTag = $request->input('custom_tag');
            $query->whereHas('photoTags.extraTags', function ($q) use ($customTag) {
                $q->where('tag_type', 'custom_tag')
                    ->whereHas('extraTag', function ($q2) use ($customTag) {
                        $q2->where('key', 'like', "%{$customTag}%");
                    });
            });
        }

        if ($request->has('picked_up')) {
            $pickedUp = $request->input('picked_up');
            if ($pickedUp === 'true') {
                $query->whereHas('photoTags', fn ($q) => $q->where('picked_up', true));
            } elseif ($pickedUp === 'false') {
                $query->whereHas('photoTags', fn ($q) => $q->where('picked_up', false));
            }
        }

        if ($request->filled('country')) {
            $query->whereHas('countryRelation', fn ($q) => $q->where('country', $request->input('country')));
        }

        if ($request->filled('state')) {
            $query->whereHas('stateRelation', fn ($q) => $q->where('state', $request->input('state')));
        }

        if ($request->filled('city')) {
            $query->whereHas('cityRelation', fn ($q) => $q->where('city', $request->input('city')));
        }

        if ($request->has('verified') && $request->input('verified') !== null) {
            $query->where('verified', (int) $request->input('verified'));
        }

        if ($request->filled('date_from')) {
            $query->where('datetime', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $end = $request->input('date_to');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
                $query->where('datetime', '<', $request->date('date_to')->addDay());
            } else {
                $query->where('datetime', '<=', $end);
            }
        }
    }
}
