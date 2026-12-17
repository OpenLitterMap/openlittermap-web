<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Services\Tags\ReviewTags;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminQueueController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
        ]);
        $perPage = min((int) ($request->per_page ?? 20), 50);

        $query = Photo::query()
            ->awaitingAdminReview()
            ->with([
                'user:id,name,username,verification_required',
                'countryRelation:id,country,shortcode',
                ...ReviewTags::RELATIONS,
            ])
            ->when($request->country_id, fn ($q) => $q->where('country_id', $request->country_id))
            ->when($request->user_id, fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->photo_id, fn ($q) => $q->where('id', $request->photo_id))
            ->when($request->date_from, fn ($q) => $q->where('created_at', '>=', $request->date_from))
            ->when($request->date_to, fn ($q) => $q->where('created_at', '<', CarbonImmutable::parse($request->date_to)->addDay()))
            ->orderBy('created_at')
            ->orderBy('id');

        $paginated = $query->paginate($perPage);

        // A page may contain several contributors. Count their full eligible backlogs in one query.
        $byUser = Photo::query()->awaitingAdminReview()
            ->whereIn('user_id', $paginated->getCollection()->pluck('user_id')->unique())
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) AS pending')
            ->pluck('pending', 'user_id');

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

        // Total pending count (unfiltered)
        $totalPending = Photo::query()->awaitingAdminReview()->count();

        $run = null;
        if ($request->filled('user_id') && $request->user()->hasRole('superadmin')) {
            $run = PhotoApprovalRun::where('user_id', $request->integer('user_id'))
                ->where('version', '>', 0)->latest('id')->first();
        }

        return response()->json([
            'approval_run' => $run?->status(),
            'success' => true,
            'reviewer_id' => $request->user()->id,
            'photos' => $photos,
            'stats' => [
                'total_pending' => $totalPending,
            ],
        ]);
    }
}
