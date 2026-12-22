<?php

namespace App\Http\Controllers\API\Tags;

use App\Actions\Tags\AddTagsToPhotoAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\PhotoTagsRequest;
use App\Http\Requests\Api\ReplacePhotoTagsRequest;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use App\Services\Photos\UploadRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PhotoTagsController extends Controller
{
    private AddTagsToPhotoAction $addTagsToPhotoActionNew;

    public function __construct(AddTagsToPhotoAction $addTagsToPhotoActionNew)
    {
        $this->addTagsToPhotoActionNew = $addTagsToPhotoActionNew;
    }

    /**
     * Attach tags to a photo.
     */
    public function store(PhotoTagsRequest $request): JsonResponse
    {
        $validatedData = $request->validated();

        $result = DB::transaction(function () use ($validatedData, $request) {
            $photo = $this->lockForTagging($validatedData['photo_id']);

            // A retried POST must not append the same tags twice.
            if ($photo->summary !== null) {
                return ['already_tagged' => true, 'photoTags' => $photo->photoTags()->get()];
            }

            // Recheck under lock. A retry of an automatically approved submission
            // may read its previous result, but must never append new tags.
            abort_if($photo->verified->isVerified(), 403);
            UploadRevision::check($photo, $request->input('revision'));

            return ['photoTags' => $this->addTagsToPhotoActionNew->run(
                Auth::id(), $photo->id, $validatedData['tags']
            )];
        });

        // Mark onboarding complete on first tag submission
        $user = Auth::user();
        if (! isset($result['already_tagged']) && $user->onboarding_completed_at === null) {
            $user->update(['onboarding_completed_at' => now()]);
        }

        return response()->json(['success' => true] + $result);
    }

    /**
     * Replace all tags on a photo (delete old tags, add new ones).
     * MetricsService handles the delta via processPhoto → doUpdate.
     */
    public function update(ReplacePhotoTagsRequest $request, MetricsService $metrics): JsonResponse
    {
        $validatedData = $request->validated();

        $photoTags = DB::transaction(function () use ($validatedData, $metrics, $request) {
            $photo = $this->lockForTagging($validatedData['photo_id']);
            UploadRevision::check($photo, $request->input('revision'));

            // Revision checks already loaded these observations for versioned clients.
            $previous = $photo->photoTags;
            $photo->unsetRelation('photoTags');
            foreach ($previous as $tag) {
                $tag->extraTags()->delete();
                $tag->delete();
            }

            if (empty($validatedData['tags'])) {
                $photo->resetTagSummary();

                // Keep the upload credit without starting metrics for a pending school photo.
                if ($photo->processed_at !== null) {
                    $metrics->processLockedPhoto($photo);
                }

                return [];
            }

            // Keep the previous summary until the action distinguishes a first submission from an edit.
            return $this->addTagsToPhotoActionNew->run(
                Auth::id(),
                $photo->id,
                $validatedData['tags'],
                replacingObservations: $previous->isNotEmpty(),
            );
        });

        // Mark onboarding complete on first tag submission — parity with store(),
        // so the auto-upload flow can tag exclusively via PUT (idempotent).
        $user = Auth::user();
        if (! empty($validatedData['tags']) && $user->onboarding_completed_at === null) {
            $user->update(['onboarding_completed_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'photoTags' => $photoTags,
        ]);
    }

    private function lockForTagging(int $photoId): Photo
    {
        // A teacher can approve between request authorization and the tag write.
        $photo = Photo::where('user_id', Auth::id())->lockForUpdate()->findOrFail($photoId);
        abort_if($photo->team_approved_at !== null, 403, 'Only a school reviewer can edit an approved photo.');

        return $photo;
    }
}
