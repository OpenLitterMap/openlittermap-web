<?php

namespace App\Http\Controllers\User;

use App\Actions\Photos\DeletePhotoAction;
use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Traits\Photos\FilterPhotos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserPhotoController extends Controller
{
    protected $paginate = 300;

    use FilterPhotos;

    /**
     * @deprecated No frontend consumer. Use POST /api/v3/tags for individual photo tagging.
     */
    public function bulkTag(Request $request): JsonResponse
    {
        return response()->json(['message' => 'Use POST /api/v3/tags for tagging'], 410);
    }

    public function destroy(Request $request, DeletePhotoAction $delete): array
    {
        $ids = $request->selectAll ? $request->exclIds : $request->inclIds;
        $selection = $this->filterPhotos(json_encode($request->filters), $request->selectAll, $ids);

        // Recheck ownership and eligibility under lock, one transaction per photo.
        foreach ($selection->pluck('id') as $id) {
            DB::transaction(function () use ($selection, $id, $delete): void {
                $photo = (clone $selection)->lockForUpdate()->find($id);
                if ($photo) {
                    $delete->deleteLocked($photo);
                }
            });
        }

        return ['success' => true];
    }

    /**
     * Return filtered array of the users photos
     *
     * @return JsonResponse
     */
    public function filter (): JsonResponse
    {
        $query = $this->filterPhotos(request()->filters);
        $paginate = $query->paginate($this->paginate);

        return response()->json([
            'count' => $paginate->total(),
            'paginate' => $paginate
        ]);
    }

    /**
     * Return non-filtered array of the users photos
     *
     * @return array
     */
    public function index ()
    {
        $paginate = Photo::select('id', 'filename', 'verified', 'datetime', 'created_at')
            ->where('user_id', auth()->user()->id)
            ->whereNull('summary')
            ->paginate($this->paginate);

        return [
            'paginate' => $paginate,
            'count' => $paginate->total()
        ];
    }

}
