<?php

namespace Tests\Feature\Locations;

use App\Enums\VerificationStatus;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LocationControllerTest extends TestCase
{
    public function test_location_tags_by_category_rank_public_verified_objects_per_category(): void
    {
        $country = Country::factory()->create();
        $food = Category::factory()->create(['key' => 'food']);
        $other = Category::factory()->create(['key' => 'other']);
        $bottle = LitterObject::factory()->create(['key' => 'bottle']);
        $can = LitterObject::factory()->create(['key' => 'can']);
        $retired = LitterObject::factory()->create(['retired_at' => now()]);
        $photos = Photo::factory()->state(['country_id' => $country->id, 'verified' => VerificationStatus::ADMIN_APPROVED]);
        $photo = $photos->create();
        foreach ([[$food, $bottle, 4], [$food, $can, 2], [$other, $can, 1], [$food, $retired, 8]] as [$category, $object, $qty]) {
            $photo->photoTags()->create([
                'category_id' => $category->id, 'litter_object_id' => $object->id, 'quantity' => $qty,
            ]);
        }
        foreach ([
            ['is_public' => false],
            ['verified' => VerificationStatus::UNVERIFIED],
            ['deleted_at' => now()],
            ['country_id' => Country::factory()],
        ] as $attributes) {
            $photos->create($attributes)->photoTags()->create([
                'category_id' => $food->id, 'litter_object_id' => $can->id, 'quantity' => 10,
            ]);
        }

        $url = "/api/locations/country/{$country->id}/tags/by-category";
        $this->getJson($url.'?top_per_category=1')->assertOk()->assertExactJson([
            'food' => [['id' => $bottle->id, 'name' => 'bottle', 'count' => 4]],
            'other' => [['id' => $can->id, 'name' => 'can', 'count' => 1]],
        ]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'food');
        $this->getJson('/api/locations/invalid/1/tags/by-category')->assertNotFound();
    }

    /**
     * Regression test: GET /api/v1/locations returned countries: 0
     * because of a manual_verify filter that excluded all countries.
     */
    public function test_locations_index_returns_countries_with_metrics()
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

    public function test_locations_index_returns_correct_structure()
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
