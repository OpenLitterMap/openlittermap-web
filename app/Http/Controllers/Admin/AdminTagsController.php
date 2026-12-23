<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TagMigrationRun;
use App\Services\Admin\TagCatalogue;
use App\Services\Admin\TagMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminTagsController extends Controller
{
    public function __construct(private TagMigrationService $service) {}

    public function index(TagCatalogue $catalogue): JsonResponse
    {
        return $this->response($catalogue->inventory() + [
            'apply_enabled' => $this->service->enabled(),
            'active' => TagMigrationRun::where('active', true)->first()?->status(),
            'history' => TagMigrationRun::whereNull('active')->latest()->get([
                'id', 'admin_id', 'old_key', 'new_key', 'type_key', 'source_category', 'destination_category',
                'state', 'total_rows', 'created_at', 'updated_at',
            ]),
        ]);
    }

    private function mapping(Request $request): array
    {
        return $request->validate([
            'source_id' => 'required|integer|min:1',
            'move' => 'sometimes|array:category,object,type|required',
            'move.category' => 'required_with:move|string|max:255',
            'move.object' => 'required_with:move|string|max:255',
            'move.type' => 'nullable|string|max:255',
        ]);
    }

    public function samples(Request $request): JsonResponse
    {
        $request->validate(['page' => 'required|integer|min:1|max:2147483647']);
        $data = $this->mapping($request);

        return $this->response($this->service->samples(
            $request->integer('source_id'), $request->integer('page'), $data['move'] ?? null
        ));
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $this->mapping($request);
        return $this->response($this->service->preview(
            $request->integer('source_id'), $request->user()->id, $data['move'] ?? null
        ));
    }

    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['preview' => 'required|string|max:4096']);

        return $this->response($this->service->confirm($request->string('preview')->toString(), $request->user()->id)->status(), 202);
    }

    public function show(string $run): JsonResponse
    {
        return $this->response(TagMigrationRun::findOrFail($run)->status());
    }

    public function recover(Request $request, string $run): JsonResponse
    {
        $this->service->recover($run, $request->user()->id);

        return $this->show($run);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
