<?php

namespace App\Http\Controllers;

use App\Actions\Photos\DeletePhotoAction;
use App\Http\Requests\User\DeletePhotoRequest;
use App\Jobs\DeletePhotoFiles;
use App\Models\Photo;
use App\Services\Metrics\MetricsService;
use App\Services\Photos\UploadRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class PhotosController extends Controller
{
    public function deleteImage(DeletePhotoRequest $request, DeletePhotoAction $delete): JsonResponse
    {
        DB::transaction(function () use ($request, $delete) {
            $photo = Photo::lockForUpdate()->findOrFail($request->photoid);
            abort_unless($request->user()->id === $photo->user_id, 403);
            UploadRevision::check($photo, $request->input('revision'));

            if ($photo->processed_at !== null) {
                app(MetricsService::class)->deletePhoto($photo);
            }
            abort_unless($photo->forceDelete(), 409, 'Photo could not be deleted.');

            DB::afterCommit(function () use ($photo, $delete) {
                try {
                    $delete->run($photo);
                } catch (Throwable $error) {
                    report($error);
                    DeletePhotoFiles::dispatch($photo->filename, $photo->five_hundred_square_filepath);
                }
            });
        });

        return response()->json(['message' => 'Photo deleted successfully!']);
    }
}
