<?php

namespace Tests\Feature\Tags;

use App\Enums\CategoryKey;
use App\Enums\VerificationStatus;
use App\Events\TagsVerifiedByAdmin;
use App\Listeners\Metrics\ProcessPhotoMetrics;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\LitterObjectType;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Litter\Tags\PhotoTagExtraTags;
use App\Models\Photo;
use App\Models\Users\User;
use Database\Seeders\Tags\GenerateTagsSeeder;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ReplacePhotoTagsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GenerateTagsSeeder::class);
    }

    private function firstSubmission(bool $trusted = false): array
    {
        $user = User::factory()->create(['verification_required' => ! $trusted]);
        $photo = Photo::factory()->for($user)->create(['verified' => 0]);
        $this->actingAs($user);
        $payload = [
            'photo_id' => $photo->id,
            'revision' => $this->getJson('/api/v3/user/photos')->assertOk()->json('photos.0.revision'),
            'tags' => [[
                'category_litter_object_id' => $this->getCloId(
                    Category::firstWhere('key', CategoryKey::Alcohol->value)->id,
                    LitterObject::firstWhere('key', 'can')->id
                ),
                'quantity' => 2,
            ]],
        ];

        $this->postJson('/api/v3/tags', $payload)->assertOk();

        return [$user, $photo, $payload];
    }

    public function test_typed_bottle_edit_preserves_explicit_category_and_rejects_an_incompatible_change_atomically(): void
    {
        [, $photo, $payload] = $this->firstSubmission();
        unset($payload['revision']);
        $unknown = LitterObjectType::where('key', 'unknown')->sole();
        $payload['tags'] = [[
            'object' => 'bottle', 'category' => 'alcohol', 'litter_object_type_id' => $unknown->id,
        ]];
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $saved = $photo->photoTags()->sole();
        $this->assertSame('alcohol', $saved->category->key);
        $this->assertSame($unknown->id, $saved->litter_object_type_id);
        $summary = $photo->fresh()->summary;

        $payload['tags'][0]['litter_object_type_id'] = LitterObjectType::where('key', 'water')->sole()->id;
        $this->putJson('/api/v3/tags', $payload)->assertUnprocessable()->assertJsonValidationErrors('tags');
        $this->assertSame($saved->getRawOriginal(), $photo->photoTags()->sole()->getRawOriginal());
        $this->assertSame($summary, $photo->fresh()->summary);
    }

    public function test_repair_rebuilds_a_missing_summary_without_awarding_a_second_contribution(): void
    {
        [$user, $photo, $payload] = $this->firstSubmission();
        $progress = $user->littercoin_progress;
        $photo->update(['summary' => null]);
        $payload['revision'] = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->assertNotNull($photo->refresh()->summary);
        $this->assertSame(1, $photo->photoTags()->count());
        $this->assertSame($progress, $user->littercoin_progress);
    }

    public function test_repair_replaces_a_summary_that_lost_its_observations(): void
    {
        [, $photo, $payload] = $this->firstSubmission();
        $photo->photoTags()->delete();
        $payload['revision'] = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(2, $photo->photoTags()->sole()->quantity);
    }

    public function test_delayed_metrics_do_not_invalidate_an_owner_edit(): void
    {
        Event::fake([TagsVerifiedByAdmin::class]);
        [, $photo, $payload] = $this->firstSubmission();
        $revision = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $savedAt = $photo->refresh()->updated_at;

        $this->travel(3)->seconds();
        $event = Event::dispatched(TagsVerifiedByAdmin::class)->first()[0];
        app(ProcessPhotoMetrics::class)->handle($event);
        $this->assertTrue($photo->refresh()->updated_at->greaterThan($savedAt));

        $payload['revision'] = $revision;
        $payload['tags'][0]['quantity'] = 3;
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(3, $photo->photoTags()->sole()->quantity);
    }

    public function test_first_submission_retry_with_original_revision_is_a_no_op(): void
    {
        [, $photo, $payload] = $this->firstSubmission();
        $this->postJson('/api/v3/tags', $payload)->assertOk()->assertJsonPath('already_tagged', true);
        $this->assertSame(2, $photo->photoTags()->sole()->quantity);
    }

    public function test_auto_approval_allows_a_revisioned_retry_without_reopening_legacy_post(): void
    {
        [, , $payload] = $this->firstSubmission(true);
        $this->postJson('/api/v3/tags', $payload)->assertOk()->assertJsonPath('already_tagged', true);
        unset($payload['revision']);
        $this->postJson('/api/v3/tags', $payload)->assertForbidden();
    }

    public function test_untrusted_edit_clears_automatic_approval(): void
    {
        [$user, , $payload] = $this->firstSubmission(true);
        $user->update(['verification_required' => true]);
        $approved = $this->getJson('/api/v3/user/photos')->assertJsonPath('photos.0.review_on_edit', true);
        $this->assertNotNull($approved->json('photos.0.approved_at'));
        $payload['revision'] = $approved->json('photos.0.revision');
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->getJson('/api/v3/user/photos')->assertJsonPath('photos.0.approved_at', null);
    }

    public function test_versioned_replacement_loads_each_previous_observation_once(): void
    {
        [, $photo, $payload] = $this->firstSubmission();
        $payload['revision'] = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $payload['tags'][0]['quantity'] = 3;
        $previousId = $photo->photoTags()->sole()->id;
        $reads = 0;
        PhotoTag::retrieved(function (PhotoTag $tag) use ($previousId, &$reads): void {
            if ($tag->id === $previousId) {
                $reads++;
            }
        });

        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->assertSame(1, $reads);
    }

    public function test_second_edit_with_a_stale_tag_revision_is_rejected(): void
    {
        [, , $payload] = $this->firstSubmission();
        $payload['revision'] = $this->getJson('/api/v3/user/photos')->json('photos.0.revision');
        $payload['tags'][0]['quantity'] = 3;
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->putJson('/api/v3/tags', $payload)->assertConflict();
    }

    public function test_replace_tags_deletes_old_tags_and_adds_new(): void
    {
        $user = User::factory()->create(['verification_required' => false]);
        $photo = Photo::factory()->create(['user_id' => $user->id]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        // Add initial tags via POST
        $this->actingAs($user)->postJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [
                ['category_litter_object_id' => $cloId, 'quantity' => 2],
            ],
        ])->assertOk();

        $this->assertDatabaseCount('photo_tags', 1);

        // Replace with different tags
        $smoking = Category::firstWhere('key', CategoryKey::Smoking->value);
        $butts = LitterObject::firstWhere('key', 'butts');
        $buttsCloId = $this->getCloId($smoking->id, $butts->id);

        $this->actingAs($user)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [
                ['category_litter_object_id' => $buttsCloId, 'quantity' => 3],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        // Old tags replaced by new
        $this->assertDatabaseCount('photo_tags', 1);
        $tag = PhotoTag::where('photo_id', $photo->id)->first();
        $this->assertEquals($buttsCloId, $tag->category_litter_object_id);
        $this->assertEquals(3, $tag->quantity);

        // Summary and XP regenerated
        $photo->refresh();
        $this->assertNotNull($photo->summary);
        $this->assertGreaterThan(0, $photo->xp);
    }

    public function test_replace_tags_allows_already_tagged_photos(): void
    {
        $user = User::factory()->create(['verification_required' => false]);
        $photo = Photo::factory()->create([
            'user_id' => $user->id,
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
        ]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        // PUT should work even on verified photos
        $this->actingAs($user)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [
                ['category_litter_object_id' => $cloId, 'quantity' => 1],
            ],
        ])->assertOk();
    }

    public function test_put_first_time_matches_post_for_trusted_user(): void
    {
        // Q1: PUT on a never-tagged photo must produce the same verified/XP as a
        // first-time POST so the auto-upload flow can tag exclusively via PUT.
        $trusted = User::factory()->create(['verification_required' => false]);
        $photo = Photo::factory()->create(['user_id' => $trusted->id, 'verified' => 0]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        $this->actingAs($trusted)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [['category_litter_object_id' => $cloId, 'quantity' => 2]],
        ])->assertOk();

        $photo->refresh();
        // Trusted user → ADMIN_APPROVED, same as a first-time POST
        $this->assertEquals(VerificationStatus::ADMIN_APPROVED->value, $photo->verified->value);
        $this->assertGreaterThan(0, $photo->xp);
        $this->assertNotNull($photo->summary);
        $this->assertDatabaseCount('photo_tags', 1);
    }

    public function test_put_first_time_marks_onboarding_complete(): void
    {
        $user = User::factory()->create([
            'verification_required' => false,
            'onboarding_completed_at' => null,
        ]);
        $photo = Photo::factory()->create(['user_id' => $user->id]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        $this->actingAs($user)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [['category_litter_object_id' => $cloId, 'quantity' => 1]],
        ])->assertOk();

        $this->assertNotNull($user->fresh()->onboarding_completed_at);
    }

    public function test_put_clearing_tags_does_not_mark_onboarding_complete(): void
    {
        $user = User::factory()->create([
            'verification_required' => false,
            'onboarding_completed_at' => null,
        ]);
        $photo = Photo::factory()->create(['user_id' => $user->id]);

        // Empty tags = clear; should not stamp onboarding
        $this->actingAs($user)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [],
        ])->assertOk();

        $this->assertNull($user->fresh()->onboarding_completed_at);
    }

    public function test_replace_tags_requires_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $photo = Photo::factory()->create(['user_id' => $owner->id]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        $this->actingAs($other)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [
                ['category_litter_object_id' => $cloId, 'quantity' => 1],
            ],
        ])->assertForbidden();
    }

    public function test_replace_tags_requires_auth(): void
    {
        $photo = Photo::factory()->create();

        $this->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [['category_litter_object_id' => 1, 'quantity' => 1]],
        ])->assertUnauthorized();
    }

    public function test_replace_tags_deletes_extra_tags(): void
    {
        $user = User::factory()->create(['verification_required' => false]);
        $photo = Photo::factory()->create(['user_id' => $user->id]);

        $alcohol = Category::firstWhere('key', CategoryKey::Alcohol->value);
        $can = LitterObject::firstWhere('key', 'can');
        $cloId = $this->getCloId($alcohol->id, $can->id);

        // Create a tag with extra tags manually
        $tag = PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $cloId,
            'category_id' => $alcohol->id,
            'litter_object_id' => $can->id,
            'quantity' => 1,
        ]);

        PhotoTagExtraTags::create([
            'photo_tag_id' => $tag->id,
            'tag_type' => 'brand',
            'tag_type_id' => 1,
            'quantity' => 1,
        ]);

        $this->assertDatabaseCount('photo_tag_extra_tags', 1);

        // Replace tags — old extra tags should be gone
        $smoking = Category::firstWhere('key', CategoryKey::Smoking->value);
        $butts = LitterObject::firstWhere('key', 'butts');
        $buttsCloId = $this->getCloId($smoking->id, $butts->id);

        $this->actingAs($user)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [
                ['category_litter_object_id' => $buttsCloId, 'quantity' => 1],
            ],
        ])->assertOk();

        // Old extra tags should be deleted
        $this->assertDatabaseMissing('photo_tag_extra_tags', ['photo_tag_id' => $tag->id]);
    }
}
