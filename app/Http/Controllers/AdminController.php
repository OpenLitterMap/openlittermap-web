<?php

namespace App\Http\Controllers;

use App\Actions\Tags\AddTagsToPhotoAction;
use App\Enums\VerificationStatus;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Littercoin;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class AdminController extends Controller
{
    public function __construct(
        private MetricsService $metricsService,
        private AddTagsToPhotoAction $addTagsAction,
    ) {
    }

    /**
     * Approve a photo — sets verified to ADMIN_APPROVED, fires metrics event.
     *
     * Idempotent: atomic WHERE prevents double-processing.
     * Photos must have tags (summary not null) before approval.
     * S3 images are NOT deleted — photos remain viewable after approval.
     */
    public function verify(Request $request): JsonResponse
    {
        $photo = Photo::findOrFail($request->photoId);

        // Precondition: photo must have tags
        if ($photo->summary === null) {
            return response()->json([
                'success' => false,
                'message' => 'Photo has no tags to approve.',
            ], 422);
        }

        $approved = $this->approve($photo);

        if (! $approved && ! $this->isApproved($photo->fresh())) {
            return $this->notInQueue();
        }

        logAdminAction($photo, Route::getCurrentRoute()->getActionMethod());

        if ($approved) {
            rewardXpToAdmin();
        }

        return response()->json([
            'success' => true,
            'approved' => $approved,
        ]);
    }

    private function isApproved(Photo $photo): bool
    {
        return $photo->verified->value >= VerificationStatus::ADMIN_APPROVED->value;
    }

    /**
     * The photo is neither approved nor one the queue lists, so an admin may not act on it.
     */
    private function notInQueue(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This photo is not in the review queue, so it cannot be approved.',
        ], 422);
    }

    /**
     * Approve a photo that is awaiting admin review, and announce it.
     */
    private function approve(Photo $photo): bool
    {
        $approved = $this->markApproved($photo);

        if ($approved) {
            $this->announceApproval($photo);
        }

        return $approved;
    }

    /**
     * The update is conditional, so a photo is only ever approved (and its event fired) once.
     */
    private function markApproved(Photo $photo): bool
    {
        return Photo::query()->awaitingAdminReview()->whereKey($photo->id)
            ->update(['verified' => VerificationStatus::ADMIN_APPROVED->value]) === 1;
    }

    private function announceApproval(Photo $photo): void
    {
        event(new TagsVerifiedByAdmin(
            $photo->id,
            $photo->user_id,
            $photo->country_id,
            $photo->state_id,
            $photo->city_id,
            $photo->team_id,
        ));
    }

    /**
     * Delete a photo — reverses metrics, soft-deletes the row.
     *
     * MetricsService::deletePhoto() runs BEFORE the soft delete.
     * If metrics reversal fails, the delete is aborted.
     */
    public function destroy(Request $request): JsonResponse
    {
        $photo = Photo::findOrFail($request->photoId);

        // Reverse metrics before soft delete (if photo was processed)
        if ($photo->processed_at !== null) {
            $this->metricsService->deletePhoto($photo);
        }

        logAdminAction($photo, Route::getCurrentRoute()->getActionMethod());

        // Detach Littercoin if linked
        $littercoin = Littercoin::where('photo_id', $photo->id)->first();

        if ($littercoin) {
            $littercoin->photo_id = null;
            $littercoin->save();
        }

        // Soft delete (SoftDeletes trait)
        $photo->delete();

        rewardXpToAdmin();

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Edit tags on a photo, then approve it.
     *
     * Replaces all existing PhotoTags with the new tag set inside a transaction.
     * Uses AddTagsToPhotoAction to create v5 PhotoTag records + generate summary + XP.
     * Then sets verified = ADMIN_APPROVED and fires metrics event.
     */
    public function updateDelete(Request $request): JsonResponse
    {
        $photo = Photo::findOrFail($request->photoId);

        $wasApproved = $this->isApproved($photo);

        if (! $wasApproved && empty($request->tags)) {
            return response()->json([
                'success' => false,
                'message' => 'A photo with no tags cannot be approved. Use Reset tags to clear them.',
            ], 422);
        }

        // Replace the tags and approve in one transaction: a photo that is not in the queue
        // with its new tags keeps its old ones.
        $approved = DB::transaction(function () use ($request, $photo, $wasApproved) {
            // Delete existing tags
            PhotoTag::where('photo_id', $photo->id)->delete();

            // Create new tags via v5 action (generates summary + XP)
            // skipVerification: admin controller handles approval + metrics itself
            $this->addTagsAction->run(
                $photo->user_id,
                $photo->id,
                $request->tags ?? [],
                skipVerification: true
            );

            if ($wasApproved) {
                return false;
            }

            if (! $this->markApproved($photo)) {
                throw new HttpResponseException($this->notInQueue());
            }

            return true;
        });

        $photo->refresh();

        // First-time approval fires the event for metrics + Littercoin.
        if ($approved) {
            $this->announceApproval($photo);
        }

        logAdminAction($photo, Route::getCurrentRoute()->getActionMethod());

        if (! $approved && $photo->is_public && $photo->processed_at !== null) {
            // Re-tag of already-approved photo — update metrics directly
            // (no Littercoin reward on re-tag, only on first approval)
            $this->metricsService->processPhoto($photo);
        }

        rewardXpToAdmin();

        return response()->json([
            'success' => true,
            'approved' => $approved,
            'photo' => $photo->fresh(),
        ]);
    }

    /**
     * Returns all the countries that have unverified photos
     * and their totals
     */
    public function getCountriesWithPhotos(): Collection
    {
        $totalsQuery = Photo::query()
            ->awaitingAdminReview()
            ->selectRaw('country_id, count(*) as total')
            ->groupBy('country_id');

        // Using DB to avoid extra appended properties
        return DB::table('countries')
            ->selectRaw('id, country, q.total')
            ->rightJoinSub($totalsQuery, 'q', 'countries.id', '=', 'q.country_id')
            ->get()
            ->keyBy('id');
    }
}
