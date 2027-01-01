<?php

namespace App\Http\Controllers;

use App\Actions\Photos\DeletePhotoAction;
use App\Http\Requests\User\DeletePhotoRequest;
use App\Models\Photo;
use App\Services\Photos\UploadRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PhotosController extends Controller
{
    public function deleteImage(DeletePhotoRequest $request, DeletePhotoAction $delete): JsonResponse
    {
        DB::transaction(function () use ($request, $delete): void {
            $photo = Photo::lockForUpdate()->findOrFail($request->photoid);
            abort_unless($request->user()->id === $photo->user_id, 403);
            UploadRevision::check($photo, $request->input('revision'));

            $delete->deleteLocked($photo);
        });

        return response()->json(['message' => 'Photo deleted successfully!']);
    }
}
