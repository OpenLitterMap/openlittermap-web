<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Photos\ApproveReviewBatch;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminReviewRequest;
use App\Jobs\EvaluateUserAchievements;
use App\Models\AdminActionLog;
use App\Models\Photo;
use App\Models\PhotoApprovalRun;
use App\Models\Users\User;
use App\Services\PhotoApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PhotoApprovalController extends Controller
{
    public function __construct(private PhotoApprovalService $approvals) {}

    /** Approve the submitted tiles only. Never rediscover the page by offset. */
    public function approvePage(AdminReviewRequest $request, User $user, ApproveReviewBatch $batch): JsonResponse
    {
        $request->validate([
            'user_id' => ['required', 'integer', 'in:'.$user->id],
            'photos' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'photos.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'photos.*.revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $revisions = [];
        foreach ($request->input('photos') as $photo) {
            $revisions[(int) $photo['id']] = $photo['revision'];
        }
        $adminId = $request->user()->id;
        $filters = $request->filters();

        return response()->json(DB::transaction(function () use ($adminId, $user, $batch, $filters, $revisions) {
            DB::table('users')->whereIn('id', [$adminId, $user->id])->orderBy('id')->lockForUpdate()->get(['id']);
            abort_if(PhotoApprovalRun::where('active_user_id', $user->id)->exists(),
                409, 'A review is already in progress.');
            abort_if(Photo::whereKey(array_keys($revisions))->where('user_id', '!=', $user->id)->exists(),
                422, 'Select photos from one contributor.');

            $eligible = $filters->apply(Photo::awaitingAdminReview()->where('user_id', $user->id));
            [$ids, $changed] = $batch->run($eligible, $revisions, $adminId, page: true);
            $result = ['approved' => count($ids), 'skipped' => count($revisions) - count($ids)];

            if ($ids) {
                AdminActionLog::record('photo_approval.page', $user->id, $result + [
                    'photo_ids' => $ids, 'xp' => count($ids),
                ], $adminId);
                DB::afterCommit(function () use ($adminId, $user, $changed) {
                    ApproveReviewBatch::syncReviewerXp($adminId);
                    if ($changed) {
                        EvaluateUserAchievements::dispatch($user->id);
                    }
                });
            }

            return $result;
        }, 3));
    }

    public function preview(Request $request, User $user): JsonResponse
    {
        $request->validate(['photo_id' => 'required|integer|min:1', 'revision' => 'required|string|size:64']);
        $preview = $this->approvals->preview($user->id, $request->user()->id, $request->integer('photo_id'), $request->revision);

        return response()->json($preview?->status() ?? ['total' => 0]);
    }

    public function show(User $user, int $run): JsonResponse
    {
        return response()->json(PhotoApprovalRun::where('user_id', $user->id)
            ->where('version', '>', 0)->findOrFail($run)->status());
    }

    public function confirm(Request $request, User $user, int $run): JsonResponse
    {
        $request->validate(['photo_id' => 'required|integer|min:1']);

        $batch = $this->approvals->confirm($user->id, $request->user()->id, $run, $request->integer('photo_id'));

        return response()->json($batch->status(), 202);
    }

    public function resume(Request $request, User $user, int $run): JsonResponse
    {
        return response()->json($this->approvals->resume($user->id, $request->user()->id, $run)->status(), 202);
    }

    public function finish(Request $request, User $user, int $run): JsonResponse
    {
        return response()->json($this->approvals->finish($user->id, $request->user()->id, $run)->status(), 202);
    }

    public function retryMail(Request $request, User $user, int $run): JsonResponse
    {
        return response()->json($this->approvals->retryMail($user->id, $request->user()->id, $run)->status(), 202);
    }
}
