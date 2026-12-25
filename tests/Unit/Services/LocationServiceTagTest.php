<?php

namespace Tests\Unit\Services;

use App\Enums\LocationType;
use App\Enums\VerificationStatus;
use App\Models\Litter\Tags\Category;
use App\Models\Location\Country;
use App\Models\Photo;
use App\Services\Locations\LocationService;
use App\Services\Points\PublicMapCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class LocationServiceTagTest extends TestCase
{
    protected LocationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new LocationService();

        // Seed test tags in database
        $this->seedTestTags();
    }

    /**
     * Seed stable catalogue IDs for the observation fixtures.
     */
    protected function seedTestTags(): void
    {
        // Objects
        DB::table('litter_objects')->insertOrIgnore([
            ['id' => 1, 'key' => 'bottle'],
            ['id' => 2, 'key' => 'can'],
            ['id' => 3, 'key' => 'wrapper'],
            ['id' => 4, 'key' => 'cup'],
            ['id' => 5, 'key' => 'bag'],
        ]);

        // Brands
        DB::table('brandslist')->insertOrIgnore([
            ['id' => 1, 'key' => 'coca-cola'],
            ['id' => 2, 'key' => 'pepsi'],
            ['id' => 3, 'key' => 'starbucks'],
        ]);

        // Materials
        DB::table('materials')->insertOrIgnore([
            ['id' => 1, 'key' => 'plastic'],
            ['id' => 2, 'key' => 'glass'],
            ['id' => 3, 'key' => 'metal'],
        ]);
    }

    private function addObjects(Country $country, array $counts, array $pickedUp = []): Photo
    {
        $photo = Photo::factory()->create([
            'country_id' => $country->id,
            'verified' => VerificationStatus::ADMIN_APPROVED,
            'is_public' => true,
        ]);
        $category = Category::factory()->create();
        foreach ($counts as $id => $quantity) {
            $photo->photoTags()->create([
                'category_id' => $category->id,
                'litter_object_id' => $id,
                'quantity' => $quantity,
                'picked_up' => in_array($id, $pickedUp, true),
            ]);
        }

        return $photo;
    }

    public function test_get_top_tags_returns_correct_format(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [1 => 10, 2 => 5]);

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('dimension_total', $result);
        $this->assertArrayHasKey('other', $result);
        $this->assertEquals(15, $result['total']);
        $this->assertEquals(15, $result['dimension_total']);
    }

    public function test_private_redis_ranking_cannot_change_public_percentages(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [1 => 5, 2 => 5]);
        $scope = "{c:{$country->id}}";
        Redis::zadd("$scope:rank:objects", 99, '3');
        Redis::hset("$scope:stats", 'litter', '109');

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $this->assertSame(10, $result['total']);
        $this->assertSame([1, 2], array_column($result['items'], 'id'));
        $this->assertEquals(50, $result['items'][0]['percentage']);
    }

    public function test_private_hash_counts_are_excluded_from_top_tags_and_other(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [1 => 20, 2 => 15, 3 => 10]);
        Redis::hset("{c:{$country->id}}:obj", '4', '100');

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id, 'objects', 2);

        $this->assertSame([1, 2], array_column($result['items'], 'id'));
        $this->assertEquals(45, $result['total']);
        $this->assertEquals(45, $result['dimension_total']);
        $this->assertEquals(10, $result['other']['count']);
    }

    public function test_empty_location_returns_empty_results(): void
    {
        $country = Country::factory()->create();

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $this->assertEmpty($result['items']);
        $this->assertEquals(0, $result['total']);
        $this->assertEquals(0, $result['dimension_total']);
        $this->assertEquals(0, $result['other']['count']);
    }

    public function test_cleanup_stats_calculation(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [1 => 25, 2 => 75], [1]);

        $result = $this->service->getPublicCleanupStats(LocationType::Country, $country->id);

        $this->assertEquals(25.0, $result['cleanup_rate']);
        $this->assertEquals(25, $result['total_picked_up']);
        $this->assertEquals(100, $result['total_tags']);
    }

    public function test_get_top_brands(): void
    {
        $country = Country::factory()->create();
        $photo = $this->addObjects($country, [1 => 100]);
        $photo->photoTags()->firstOrFail()->attachExtraTags([
            ['id' => 1, 'quantity' => 30],
            ['id' => 2, 'quantity' => 20],
            ['id' => 3, 'quantity' => 10],
        ], 'brand');

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id, 'brands', 3);

        $this->assertCount(3, $result['items']);
        $this->assertEquals(100, $result['total']);
        $this->assertEquals(60, $result['dimension_total']);

        // Check that brand names are resolved
        $this->assertEquals('coca-cola', $result['items'][0]['name']);
        $this->assertEquals('pepsi', $result['items'][1]['name']);
        $this->assertEquals('starbucks', $result['items'][2]['name']);
    }

    public function test_results_are_cached(): void
    {
        $country = Country::factory()->create();
        $photo = $this->addObjects($country, [1 => 10]);

        $result1 = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $key = PublicMapCache::locationTagPrefix(LocationType::Country, $country->id).':objects';
        $this->assertIsArray(Cache::get($key)['items'][0]);
        $photo->photoTags()->update(['quantity' => 20]);

        $result2 = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $this->assertEquals($result1, $result2);
        $this->assertEquals(10, $result2['total']);

        $this->travel(11)->minutes();
        $result3 = $this->service->getPublicTopTags(LocationType::Country, $country->id);
        $this->assertEquals(20, $result3['total']);
    }

    public function test_percentage_calculations_with_zero_total(): void
    {
        $country = Country::factory()->create();

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id);

        $this->assertEmpty($result['items']);
        $this->assertEquals(0, $result['total']);
        $this->assertEquals(0, $result['dimension_total']);
        $this->assertEquals(0, $result['other']['percentage']);
    }

    public function test_get_tag_summary_returns_all_sections(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [1 => 100]);

        $result = $this->service->getPublicTagSummary(LocationType::Country, $country->id);

        $this->assertArrayHasKey('top_objects', $result);
        $this->assertArrayHasKey('top_brands', $result);
        $this->assertArrayHasKey('top_materials', $result);
        $this->assertArrayHasKey('total_tags', $result);
        $this->assertEquals(100, $result['total_tags']);
    }

    public function test_sorting_maintains_correct_order(): void
    {
        $country = Country::factory()->create();
        $this->addObjects($country, [5 => 3, 4 => 7, 3 => 15, 2 => 10, 1 => 5]);

        $result = $this->service->getPublicTopTags(LocationType::Country, $country->id, 'objects', 3);

        // Should be sorted by count descending
        $this->assertEquals(15, $result['items'][0]['count']);
        $this->assertEquals(10, $result['items'][1]['count']);
        $this->assertEquals(7, $result['items'][2]['count']);
        $this->assertEquals(8, $result['other']['count']);
    }
}
