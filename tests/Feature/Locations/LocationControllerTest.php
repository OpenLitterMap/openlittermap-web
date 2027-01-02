<?php

namespace Tests\Feature\Locations;

use App\Enums\VerificationStatus;
use App\Models\Litter\Tags\BrandList;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\CustomTagNew;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\Materials;
use App\Models\Location\City;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LocationControllerTest extends TestCase
{
    #[TestWith(['top'])]
    #[TestWith(['summary'])]
    #[TestWith(['cleanup'])]
    #[TestWith(['trending'])]
    #[TestWith(['by-category'])]
    public function test_tag_routes_resolve_location_types(string $endpoint): void
    {
        $this->getJson("/api/locations/country/1/tags/$endpoint")->assertOk();
        $this->getJson("/api/locations/state/1/tags/$endpoint")->assertOk();
        $this->getJson("/api/locations/city/1/tags/$endpoint")->assertOk();
        $this->getJson("/api/locations/invalid/1/tags/$endpoint")->assertNotFound();
        $this->getJson("/api/locations/global/1/tags/$endpoint")->assertNotFound();
        $this->getJson("/api/locations/city/invalid/tags/$endpoint")->assertNotFound();
        $this->getJson("/api/locations/city/0/tags/$endpoint")->assertNotFound();
        $this->getJson("/api/locations/city/99999999999999999999/tags/$endpoint")->assertNotFound();
    }

    #[TestWith(['/api/locations'])]
    #[TestWith(['/api/v1/locations'])]
    public function test_location_details_share_the_tag_route_bindings(string $prefix): void
    {
        $country = Country::factory()->create();
        $this->getJson("$prefix/country/$country->id")->assertOk()->assertJsonPath('location.id', $country->id);
        $this->getJson("$prefix/global/1")->assertNotFound();
        $this->getJson("$prefix/city/abc")->assertNotFound();
    }

    private function verifiedPhoto(Country $country, array $attributes = []): Photo
    {
        return Photo::factory()->create($attributes + [
            'country_id' => $country->id,
            'verified' => VerificationStatus::ADMIN_APPROVED,
            'is_public' => true,
        ]);
    }

    public function test_category_rankings_use_the_recorded_category_and_cache_before_limiting(): void
    {
        $country = Country::factory()->create();
        $photo = $this->verifiedPhoto($country);
        $food = Category::factory()->create(['key' => 'food']);
        $other = Category::factory()->create(['key' => 'other']);
        $bottle = LitterObject::factory()->create(['key' => 'bottle']);
        $can = LitterObject::factory()->create(['key' => 'can']);
        foreach ([[$food, $bottle, 4], [$food, $can, 2], [$other, $can, 1]] as [$category, $object, $qty]) {
            $photo->photoTags()->create([
                'category_id' => $category->id, 'litter_object_id' => $object->id, 'quantity' => $qty,
            ]);
        }

        $url = "/api/locations/country/{$country->id}/tags/by-category";
        $this->getJson($url.'?top_per_category=1')->assertOk()->assertExactJson([
            'food' => [['id' => $bottle->id, 'name' => 'bottle', 'count' => 4]],
            'other' => [['id' => $can->id, 'name' => 'can', 'count' => 1]],
        ]);

        DB::enableQueryLog();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'food');
        $this->assertStringNotContainsString('photo_tags', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();

        $photo->update(['is_public' => false]);
        $this->getJson($url)->assertOk()->assertContent('{}');
    }

    #[TestWith(['private'])]
    #[TestWith(['unverified'])]
    #[TestWith(['deleted'])]
    #[TestWith(['elsewhere'])]
    #[TestWith(['retired'])]
    public function test_location_rankings_exclude_ineligible_objects(string $case): void
    {
        $country = Country::factory()->create();
        $attributes = match ($case) {
            'private' => ['is_public' => false],
            'unverified' => ['verified' => VerificationStatus::UNVERIFIED],
            'deleted' => ['deleted_at' => now()],
            'elsewhere' => ['country_id' => Country::factory()],
            'retired' => [],
        };
        $object = LitterObject::factory()->create(['retired_at' => $case === 'retired' ? now() : null]);
        $this->verifiedPhoto($country, $attributes)->photoTags()->create([
            'category_id' => Category::factory()->create()->id, 'litter_object_id' => $object->id, 'quantity' => 10,
        ]);

        $url = "/api/locations/country/{$country->id}/tags";
        $this->getJson("$url/by-category")->assertOk()->assertContent('{}');
        $this->getJson("$url/top")->assertOk()->assertJsonCount(0, 'items');
    }

    #[TestWith(['private'])]
    #[TestWith(['unverified'])]
    #[TestWith(['deleted'])]
    #[TestWith(['force-deleted'])]
    public function test_withdrawals_only_expire_affected_location_tag_caches(string $change): void
    {
        $country = Country::factory()->create();
        $other = Country::factory()->create();
        $state = State::factory()->create(['country_id' => $country->id]);
        $city = City::factory()->create(['country_id' => $country->id, 'state_id' => $state->id]);
        $photo = $this->verifiedPhoto($country, ['state_id' => $state->id, 'city_id' => $city->id]);
        $photo->photoTags()->create([
            'category_id' => Category::factory()->create()->id,
            'litter_object_id' => LitterObject::factory()->create()->id,
            'quantity' => 3,
        ]);
        $locations = ["country/$country->id", "state/$state->id", "city/$city->id"];
        foreach ($locations as $location) {
            $this->getJson("/api/locations/$location/tags/top")->assertOk()->assertJsonPath('total', 3);
        }
        $otherUrl = "/api/locations/country/$other->id/tags/summary";
        $this->getJson($otherUrl)->assertOk();

        match ($change) {
            'private' => $photo->update(['is_public' => false]),
            'unverified' => $photo->update(['verified' => VerificationStatus::UNVERIFIED]),
            'deleted' => $photo->delete(),
            'force-deleted' => $photo->forceDelete(),
        };

        foreach ($locations as $location) {
            $this->getJson("/api/locations/$location/tags/top")->assertOk()->assertJsonPath('total', 0);
        }
        DB::enableQueryLog();
        $this->getJson($otherUrl)->assertOk();
        $this->assertStringNotContainsString('photo_tags', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
    }

    public function test_a_change_of_country_refreshes_both_rankings(): void
    {
        $from = Country::factory()->create();
        $to = Country::factory()->create();
        $photo = $this->verifiedPhoto($from);
        $photo->photoTags()->create([
            'category_id' => Category::factory()->create()->id,
            'litter_object_id' => LitterObject::factory()->create()->id,
            'quantity' => 3,
        ]);
        $source = "/api/locations/country/$from->id/tags/summary";
        $destination = "/api/locations/country/$to->id/tags/summary";
        $this->getJson($source)->assertOk()->assertJsonPath('total_tags', 3);
        $this->getJson($destination)->assertOk()->assertJsonPath('total_tags', 0);

        $photo->update(['country_id' => $to->id]);

        $this->getJson($source)->assertOk()->assertJsonPath('total_tags', 0);
        $this->getJson($destination)->assertOk()->assertJsonPath('total_tags', 3);
    }

    public function test_empty_brand_ranking_preserves_the_location_object_total(): void
    {
        $country = Country::factory()->create();
        $this->verifiedPhoto($country)->photoTags()->create([
            'category_id' => Category::factory()->create()->id,
            'litter_object_id' => LitterObject::factory()->create()->id,
            'quantity' => 3,
        ]);

        $this->getJson("/api/locations/country/{$country->id}/tags/top?dimension=brands")
            ->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('dimension_total', 0)->assertJsonPath('total', 3);
    }

    public function test_location_tag_quantities_and_cleanup_use_verified_observations(): void
    {
        $country = Country::factory()->create();
        $photo = $this->verifiedPhoto($country);
        $category = Category::factory()->create();
        $object = LitterObject::factory()->create();
        $tag = $photo->photoTags()->create([
            'category_id' => $category->id, 'litter_object_id' => $object->id, 'quantity' => 3, 'picked_up' => true,
        ]);
        $photo->photoTags()->create([
            'category_id' => $category->id, 'litter_object_id' => LitterObject::factory()->create()->id,
            'quantity' => 1, 'picked_up' => false,
        ]);
        $tag->attachExtraTags([['id' => BrandList::create(['key' => 'sample'])->id, 'quantity' => 2]], 'brand');
        $tag->attachExtraTags([['id' => Materials::create(['key' => 'glass'])->id]], 'material');
        $tag->attachExtraTags([
            ['id' => CustomTagNew::create(['key' => 'approved', 'approved' => true])->id],
            ['id' => CustomTagNew::create(['key' => 'pending', 'approved' => false])->id],
        ], 'custom_tag');

        $url = "/api/locations/country/{$country->id}/tags";
        $this->getJson("$url/top?limit=1")->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $object->id)->assertJsonPath('other.count', 1);
        $this->getJson("$url/top?dimension=categories")->assertOk()->assertJsonPath('items.0.count', 4);
        $this->getJson("$url/top?dimension=custom")->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'approved')->assertJsonPath('items.0.count', 3);
        $this->getJson("$url/summary")->assertOk()->assertJsonPath('total_tags', 4)
            ->assertJsonPath('top_brands.0.count', 2)->assertJsonPath('top_materials.0.count', 3);
        $this->getJson("$url/cleanup")->assertOk()->assertExactJson([
            'total_tags' => 4, 'total_picked_up' => 3, 'cleanup_rate' => 75,
        ]);
    }

    public function test_trending_compares_upload_months_across_the_year_boundary(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 1, 15));
        $country = Country::factory()->create();
        $object = LitterObject::factory()->create(['key' => 'can']);
        $category = Category::factory()->create();
        foreach ([
            ['2025-11-30', 15, true],
            ['2025-12-31', 2, true],
            ['2026-01-01', 5, true],
            ['2026-01-02', 20, false],
        ] as [$date, $quantity, $public]) {
            $photo = $this->verifiedPhoto($country, ['created_at' => $date, 'is_public' => $public]);
            $photo->photoTags()->create([
                'litter_object_id' => $object->id, 'category_id' => $category->id, 'quantity' => $quantity,
            ]);
        }

        $this->getJson("/api/locations/country/{$country->id}/tags/trending")->assertOk()->assertExactJson([
            'items' => [['id' => $object->id, 'name' => 'can', 'count' => 5, 'previous_count' => 2, 'change' => 3]],
        ]);
    }

    /**
     * Regression test: GET /api/v1/locations returned countries: 0
     * because of a manual_verify filter that excluded all countries.
     */
    public function test_locations_index_returns_countries_with_metrics(): void
    {
        $country = Country::factory()->create();
        $state = State::factory()->create(['country_id' => $country->id]);

        Photo::factory()->create([
            'country_id' => $country->id,
            'state_id' => $state->id,
            'is_public' => true,
        ]);

        // Insert all-time metrics for this country (timescale 0, location_type 1 = country)
        DB::table('metrics')->insert([
            'timescale' => 0,
            'location_type' => 1,
            'location_id' => $country->id,
            'user_id' => 0,
            'bucket_date' => '1970-01-01',
            'year' => 0,
            'month' => 0,
            'week' => 0,
            'uploads' => 1,
            'tags' => 5,
            'litter' => 5,
            'xp' => 5,
        ]);

        $response = $this->getJson('/api/v1/locations');

        $response->assertOk();
        $response->assertJsonPath('location_type', 'country');
        $response->assertJsonPath('stats.countries', 1);

        $locations = $response->json('locations');
        $this->assertCount(1, $locations);
        $this->assertEquals($country->id, $locations[0]['id']);
        $this->assertGreaterThan(0, $locations[0]['total_tags']);
    }

    public function test_locations_index_returns_correct_structure(): void
    {
        $response = $this->getJson('/api/v1/locations');

        $response->assertOk();
        $response->assertJsonStructure([
            'stats' => ['photos', 'tags', 'countries'],
            'activity',
            'locations',
            'location_type',
            'breadcrumbs',
        ]);
        $response->assertJsonPath('location_type', 'country');
    }
}
