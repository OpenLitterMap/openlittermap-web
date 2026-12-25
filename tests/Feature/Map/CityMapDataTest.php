<?php

namespace Tests\Feature\Map;

use App\Enums\VerificationStatus;
use App\Models\Location\City;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Users\User;
use Tests\TestCase;

class CityMapDataTest extends TestCase
{
    public function test_tag_search_handles_a_photo_after_its_contributor_is_deleted(): void
    {
        $photo = Photo::factory()->create(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $photo->customTags()->create(['tag' => 'anonymous']);
        $photo->user()->delete();

        $this->getJson('/api/tags-search?custom_tag=anonymous')->assertOk()
            ->assertJsonPath('features.0.properties.photo_id', $photo->id)
            ->assertJsonPath('features.0.properties.name', null)
            ->assertJsonPath('features.0.properties.username', null)
            ->assertJsonPath('features.0.properties.social', null);
    }

    public function test_both_legacy_maps_mask_safeguarded_contributors_after_approval(): void
    {
        $team = Team::factory()->create(['safeguarding' => true]);
        $user = User::factory()->create(['show_name_maps' => true, 'show_username_maps' => true]);
        $photo = Photo::factory()->create([
            'city_id' => City::factory()->create(['city' => 'Cork'])->id,
            'team_id' => $team->id,
            'user_id' => $user->id,
            'verified' => 2,
        ]);
        $photo->update(['is_public' => true]);
        $photo->customTags()->create(['tag' => 'schooltest']);

        foreach (['/api/city?city=Cork' => 'litterGeojson.', '/api/tags-search?custom_tag=schooltest' => ''] as $url => $prefix) {
            $props = $this->getJson($url)->assertOk()->json($prefix . 'features.0.properties');
            $this->assertSame($photo->id, $props['photo_id']);
            foreach (['name', 'username', 'social', 'display_name'] as $field) {
                $this->assertNull($props[$field] ?? null, $field);
            }
        }
    }

    public function test_legacy_team_points_apply_safeguarding_to_other_members(): void
    {
        $team = Team::factory()->create(['safeguarding' => true]);
        $member = User::factory()->create();
        $owner = User::factory()->create(['show_name_maps' => true, 'show_username_maps' => true]);
        $team->users()->attach([$member->id, $owner->id]);
        $photo = Photo::factory()->create(['user_id' => $owner->id, 'team_id' => $team->id, 'verified' => 2]);
        $url = "/api/teams/points/{$team->id}";
        $this->actingAs($member)->getJson($url)->assertOk()
            ->assertJsonPath('features.0.properties.photo_id', $photo->id)
            ->assertJsonPath('features.0.properties.name', null)
            ->assertJsonPath('features.0.properties.username', null)
            ->assertJsonPath('features.0.properties.social', null);
        $team->update(['safeguarding' => false]);
        $this->getJson($url)->assertJsonPath('features.0.properties.username', $owner->username);
    }

    public function test_custom_tag_suggestions_count_only_verified_public_photos(): void
    {
        foreach ([[true, 2], [false, 2], [true, 0], [true, 1]] as [$public, $verified]) {
            $photo = Photo::factory()->create(['is_public' => $public, 'verified' => $verified]);
            $photo->customTags()->create(['tag' => 'mapexample']);
            if (! $public || $verified < 2) {
                $photo->customTags()->create(['tag' => 'mapexcluded']);
            }
        }
        $this->getJson('/api/global/search/custom-tags?search=mapex')
            ->assertOk()->assertJsonCount(1, 'tags')
            ->assertJsonPath('tags.0.tag', 'mapexample')->assertJsonPath('tags.0.total', 1);
    }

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
