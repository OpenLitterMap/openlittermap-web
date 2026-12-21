<?php

namespace Tests\Feature\Map;

use App\Models\Location\City;
use App\Models\Photo;
use Tests\TestCase;

class CityMapDataTest extends TestCase
{
    public function test_city_data_returns_verified_public_photos_only(): void
    {
        $city = City::factory()->create(['city' => 'Cork']);

        foreach ([0, 1, 2] as $verified) {
            Photo::factory()->create([
                'city_id' => $city->id,
                'is_public' => true,
                'verified' => $verified,
            ]);
        }

        Photo::factory()->create([
            'city_id' => $city->id,
            'is_public' => false,
            'verified' => 2,
        ]);

        $response = $this->getJson('/api/city?city=Cork');

        $response->assertOk();
        $response->assertJsonCount(1, 'litterGeojson.features');
        $response->assertJsonPath('litterGeojson.features.0.properties.verified', 2);
    }
}
