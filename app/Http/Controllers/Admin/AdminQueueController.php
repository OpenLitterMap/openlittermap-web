<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReviewRequest;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Services\Tags\ReviewTags;
use Illuminate\Http\JsonResponse;

class AdminQueueController extends Controller
{
    public function __invoke(AdminReviewRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $perPage = min((int) ($request->per_page ?? 20), 50);

        $query = $filters->apply(Photo::query()->awaitingAdminReview())
            ->with([
                'user' => fn ($user) => $user->withoutGlobalScope('photosCount')->without('team')
                    ->select(['id', 'name', 'username', 'verification_required']),
                'countryRelation:id,country,shortcode',
                ...ReviewTags::RELATIONS,
            ])
            ->orderBy('created_at')
            ->orderBy('id');

        $paginated = $query->paginate($perPage);

        // A page may contain several contributors. Count their full eligible backlogs in one query.
        $userIds = $paginated->getCollection()->pluck('user_id')->unique();
        $byUser = [];
        if ($filters->isUserOnly()) {
            $byUser[$request->integer('user_id')] = $paginated->total();
        } elseif ($userIds->isNotEmpty()) {
            $byUser = Photo::query()->awaitingAdminReview()
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->selectRaw('user_id, COUNT(*) AS pending')
                ->pluck('pending', 'user_id');
        }

        // Transform photos — build response manually to avoid Location accessor issues
        $photos = $paginated->through(function (Photo $photo) use ($byUser) {
            $tags = ReviewTags::forPhoto($photo);
            return [
                'id' => $photo->id,
                'user_id' => $photo->user_id,
                'user_pending' => (int) ($byUser[$photo->user_id] ?? 0),
                'lat' => $photo->lat,
                'lon' => $photo->lon,
                'filename' => $photo->filename,
                'preview_url' => $photo->five_hundred_square_filepath ?: null,
                'page_revision' => ReviewTags::pageRevision($photo, $tags),
                'country_id' => $photo->country_id,
                'state_id' => $photo->state_id,
                'city_id' => $photo->city_id,
                'verified' => $photo->verified,
                'summary' => $photo->summary,
                'total_tags' => $photo->total_tags,
                'xp' => $photo->xp,
                'created_at' => $photo->created_at,
                'user' => $photo->user ? [
                    'id' => $photo->user->id,
                    'name' => $photo->user->name,
                    'username' => $photo->user->username,
                    'is_trusted' => ! $photo->user->verification_required,
                ] : null,
                'country_relation' => $photo->countryRelation ? [
                    'id' => $photo->countryRelation->id,
                    'country' => $photo->countryRelation->country,
                    'shortcode' => $photo->countryRelation->shortcode,
                ] : null,
                'new_tags' => $tags,
                'revision' => ReviewTags::revision($photo, $tags),
            ];
        });

        // Dashboard selections already have a global snapshot. Keep the legacy response by default.
        $totalPending = $filters->isEmpty() ? $paginated->total() : null;
        if ($totalPending === null && $request->boolean('include_total', true)) {
            $totalPending = Photo::awaitingAdminReview()->count();
        }

        $run = null;
        if ($request->filled('user_id') && $request->user()->hasRole('superadmin')) {
            $run = PhotoApprovalRun::where('user_id', $request->integer('user_id'))
                ->where('version', '>', 0)->latest('id')->first();
        }

        return response()->json([
            'approval_run' => $run?->status(),
            'success' => true,
            'reviewer_id' => $request->user()->id,
            'filter_context' => $filters->context(),
            'photos' => $photos,
            'stats' => [
                'total_pending' => $totalPending,
            ],
        ]);
    }
}
