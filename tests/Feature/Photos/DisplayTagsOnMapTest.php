<?php

namespace Tests\Feature\Photos;

use App\Models\Photo;
use Tests\TestCase;

class DisplayTagsOnMapTest extends TestCase
{
    public function test_a_user_can_filter_photos_by_their_custom_tag(): void
    {
        for ($i = 0; $i < 10; $i++) {
            /** @var Photo $photo */
            $photo = Photo::factory()->create(['verified' => 2]);
            $photo->customTags()->create(['tag' => "tag_{$i}"]);
        }

        $response = $this->getJson('/api/tags-search?custom_tag=tag_1');

        $response->assertOk();
        $response->assertJsonCount(1, 'features');
        $response->assertJson([
            'features' => [
                ['properties' => ['custom_tags' => ['tag_1']]]
            ]
        ]);
    }

    public function test_a_user_can_filter_photos_by_many_custom_tags(): void
    {
        $photo1 = Photo::factory()->create(['verified' => 2]);
        $photo1->customTags()->create(['tag' => "tag_1"]);
        $photo2 = Photo::factory()->create(['verified' => 2]);
        $photo2->customTags()->createMany([['tag' => "tag_1"], ['tag' => "tag_2"]]);
        $photo3 = Photo::factory()->create(['verified' => 2]);
        $photo3->customTags()->createMany([['tag' => "tag_1"], ['tag' => "tag_2"], ['tag' => "tag_3"]]);
        $photo4 = Photo::factory()->create(['verified' => 2]);
        $photo4->customTags()->createMany([['tag' => "tag_1"], ['tag' => "tag_2"], ['tag' => "tag_3"], ['tag' => "tag_4"]]);

        $response = $this->getJson('/api/tags-search?custom_tags=tag_1,tag_2,tag_3');

        $response->assertOk();
        // Controller uses whereIn (OR match) — returns photos with ANY of the tags
        $response->assertJsonCount(4, 'features');
    }

    public function test_tag_search_returns_verified_photos_only(): void
    {
        $unverified = Photo::factory()->create(['verified' => 0]);
        $unverified->customTags()->create(['tag' => 'shared_tag']);
        $verified = Photo::factory()->create(['verified' => 2]);
        $verified->customTags()->create(['tag' => 'shared_tag']);

        $response = $this->getJson('/api/tags-search?custom_tag=shared_tag');

        $response->assertOk();
        $response->assertJsonCount(1, 'features');
        $response->assertJsonPath('features.0.properties.photo_id', $verified->id);
    }
}
