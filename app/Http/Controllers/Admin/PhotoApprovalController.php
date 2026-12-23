<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApprovePageRequest;
use App\Models\PhotoApprovalRun;
use App\Models\Users\User;
use App\Services\PhotoApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PhotoApprovalController extends Controller
{
    public function __construct(private PhotoApprovalService $approvals) {}

    public function approvePage(ApprovePageRequest $request, int $user): JsonResponse
    {
        return response()->json($this->approvals->approvePage(
            $user, $request->user()->id, $request->filters(), $request->revisions()
        ));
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
