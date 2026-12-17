<?php

namespace App\Http\Controllers\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use App\Services\Tags\ReviewTags;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class AdminResetTagsController extends Controller
{
    public function __construct(
        private MetricsService $metricsService,
    ) {
    }

    /**
     * Reset all tags on a photo — reverses metrics, deletes tags, resets to unverified.
     *
     * Only works on photos not yet admin-approved.
     */
    public function __invoke(Request $request)
    {
        $reset = DB::transaction(function () use ($request) {
            // Serialize with the bulk worker so a stale reset cannot undo a committed approval.
            $photo = Photo::lockForUpdate()->findOrFail($request->photoId);
            ReviewTags::checkRevision($request, $photo);
            if ($photo->verified->value >= VerificationStatus::ADMIN_APPROVED->value) {
                return false;
            }

            if ($photo->processed_at !== null) {
                $this->metricsService->deletePhoto($photo);
            }
            PhotoTag::where('photo_id', $photo->id)->delete();
            $photo->update([
                'verified' => VerificationStatus::UNVERIFIED->value,
                'summary' => null, 'xp' => 0, 'total_tags' => 0,
            ]);
            logAdminAction($photo, Route::getCurrentRoute()->getActionMethod());

            return true;
        }, 3);
        if ($reset) {
            rewardXpToAdmin();
        }

        return ['success' => true];
    }
}
