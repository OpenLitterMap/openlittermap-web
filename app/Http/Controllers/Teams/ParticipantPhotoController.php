<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Photos\DeletePhotoAction;
use App\Http\Controllers\Controller;
use App\Models\Photo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ParticipantPhotoController extends Controller
{
    /**
     * List this participant's photos.
     *
     * GET /api/participant/photos
     */
    public function index(Request $request): JsonResponse
    {
        $participant = $request->attributes->get('participant');
        $team = $request->attributes->get('participant_team');

        $photos = Photo::where('team_id', $team->id)
            ->where('participant_id', $participant->id)
            ->orderByDesc('created_at')
            ->select([
                'id', 'filename', 'lat', 'lon', 'verified', 'is_public',
                'team_approved_at', 'total_tags', 'summary', 'created_at',
            ])
            ->paginate(20);

        return response()->json([
            'success' => true,
            'photos' => $photos,
        ]);
    }

    /**
     * Delete own photo (only before teacher approval).
     *
     * DELETE /api/participant/photos/{photo}
     */
    public function destroy(Request $request, Photo $photo, DeletePhotoAction $deletePhotoAction): JsonResponse
    {
        $participant = $request->attributes->get('participant');

        $deleted = DB::transaction(function () use ($photo, $participant) {
            $locked = Photo::lockForUpdate()->findOrFail($photo->id);
            abort_unless((int) $locked->participant_id === (int) $participant->id, 403, 'Not your photo.');
            abort_if($locked->team_approved_at !== null, 422, 'Cannot delete approved photos.');

            $locked->forceDelete();

            return $locked;
        });
        $deletePhotoAction->run($deleted);

        return response()->json([
            'success' => true,
            'message' => 'Photo deleted.',
        ]);
    }
}
