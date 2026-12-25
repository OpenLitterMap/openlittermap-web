<?php

namespace App\Http\Controllers\Location;

use App\Enums\LocationType;
use App\Http\Controllers\Controller;
use App\Services\Locations\LocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    public function __construct(private readonly LocationService $service) {}

    /**
     * Get top tags for a location
     * GET /api/locations/{type}/{id}/tags/top
     */
    public function top(Request $request, LocationType $locationType, int $locationId): JsonResponse
    {
        $validated = $request->validate([
            'dimension' => 'in:objects,categories,materials,brands,custom',
            'limit' => 'integer|min:1|max:100'
        ]);

        $dimension = $validated['dimension'] ?? 'objects';
        $limit = $validated['limit'] ?? 20;

        $data = $this->service->getPublicTopTags($locationType, $locationId, $dimension, $limit);

        return response()->json($data);
    }

    /**
     * Get comprehensive tag summary
     * GET /api/locations/{type}/{id}/tags/summary
     */
    public function summary(LocationType $locationType, int $locationId): JsonResponse
    {
        $data = $this->service->getPublicTagSummary($locationType, $locationId);

        return response()->json($data);
    }

    /**
     * Get tags grouped by category
     * GET /api/locations/{type}/{id}/tags/by-category
     */
    public function byCategory(Request $request, LocationType $locationType, int $locationId): JsonResponse
    {
        $validated = $request->validate([
            'top_per_category' => 'integer|min:1|max:20'
        ]);

        $topPerCategory = $validated['top_per_category'] ?? 5;

        $data = $this->service->getTagsByCategory($locationType, $locationId, $topPerCategory);

        // Keep the category map a JSON object even when it is empty.
        return response()->json((object) $data);
    }

    /**
     * Get cleanup/picked-up statistics
     * GET /api/locations/{type}/{id}/tags/cleanup
     */
    public function cleanup(LocationType $locationType, int $locationId): JsonResponse
    {
        $data = $this->service->getPublicCleanupStats($locationType, $locationId);

        return response()->json($data);
    }

    /**
     * Get trending tags (month over month)
     * GET /api/locations/{type}/{id}/tags/trending
     */
    public function trending(Request $request, LocationType $locationType, int $locationId): JsonResponse
    {
        $validated = $request->validate([
            'dimension' => 'in:objects,brands,materials',
            'limit' => 'integer|min:1|max:50'
        ]);

        $dimension = $validated['dimension'] ?? 'objects';
        $limit = $validated['limit'] ?? 10;

        $data = $this->service->getTrendingTags($locationType, $locationId, $dimension, $limit);

        return response()->json($data);
    }
}
