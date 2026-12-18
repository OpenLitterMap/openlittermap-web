<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminQueueTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $regularUser;
    protected Country $country;
    protected Country $countryB;
    protected State $state;
    protected Category $smokingCategory;
    protected LitterObject $cigaretteButt;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->country = Country::factory()->create(['shortcode' => 'IE', 'country' => 'Ireland']);
        $this->countryB = Country::factory()->create(['shortcode' => 'US', 'country' => 'United States']);
        $this->state = State::factory()->create([
            'country_id' => $this->country->id,
            'state' => 'Cork',
        ]);

        $this->smokingCategory = Category::firstOrCreate(['key' => 'smoking']);
        $this->cigaretteButt = LitterObject::firstOrCreate(['key' => 'cigarette_butt']);
        $this->smokingCategory->litterObjects()->syncWithoutDetaching([$this->cigaretteButt->id]);

        $this->admin = User::factory()->create();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin->assignRole('admin');

        $this->regularUser = User::factory()->create();
    }

    /**
     * Create a tagged public photo ready for admin review.
     */
    protected function createPendingPhoto(array $overrides = []): Photo
    {
        $photo = Photo::factory()->create(array_merge([
            'user_id' => $this->regularUser->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'is_public' => true,
            'verified' => VerificationStatus::VERIFIED->value,
            'total_tags' => 3,
            'summary' => json_encode(['smoking' => ['cigarette_butt' => 3]]),
            'xp' => 3,
        ], $overrides));

        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($this->smokingCategory->id, $this->cigaretteButt->id),
            'category_id' => $this->smokingCategory->id,
            'litter_object_id' => $this->cigaretteButt->id,
            'quantity' => 3,
            'picked_up' => true,
        ]);

        return $photo;
    }

    // ─── Fetch pending photos ─────────────────────────────

    public function test_admin_can_fetch_pending_photos(): void
    {
        $photo = $this->createPendingPhoto();

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('stats.total_pending', 1)
            ->assertJsonCount(1, 'photos.data');

        // Check photo structure includes new_tags with CLO fields
        $photoData = $response->json('photos.data.0');
        $this->assertEquals($photo->id, $photoData['id']);
        $this->assertNotEmpty($photoData['new_tags']);
        $this->assertEquals('cigarette_butt', $photoData['new_tags'][0]['object']['key']);
        $this->assertArrayHasKey('category_litter_object_id', $photoData['new_tags'][0]);
        $this->assertNotNull($photoData['new_tags'][0]['category_litter_object_id']);
        $this->assertArrayHasKey('litter_object_type_id', $photoData['new_tags'][0]);
    }

    public function test_response_includes_user_and_country(): void
    {
        $this->createPendingPhoto();

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk();

        $photoData = $response->json('photos.data.0');
        $this->assertArrayHasKey('user', $photoData);
        $this->assertArrayHasKey('country_relation', $photoData);
    }

    public function test_map_coordinates_and_contributor_total_are_independent_of_queue_filters(): void
    {
        $point = $this->createPendingPhoto(['lat' => 0, 'lon' => -8.47]);
        $this->createPendingPhoto(['country_id' => $this->countryB->id]);
        $this->createPendingPhoto(['user_id' => User::factory()->create()->id]);
        $private = $this->createPendingPhoto(['is_public' => false]);
        $this->createPendingPhoto(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $this->createPendingPhoto(['summary' => null]);
        $this->createPendingPhoto()->delete();

        $row = $this->actingAsAdmin($this->admin)
            ->getJson("/api/admin/photos?photo_id={$point->id}&user_id={$point->user_id}")
            ->assertOk()
            ->assertJsonPath('photos.total', 1)
            ->assertJsonPath('stats.total_pending', 3)
            ->assertJsonPath('photos.data.0.user_pending', 2)
            ->json('photos.data.0');

        $this->assertNotNull($row['lat']);
        $this->assertSame(0.0, (float) $row['lat']);
        $this->assertSame(-8.47, (float) $row['lon']);
        $this->getJson("/api/points/{$point->id}")->assertOk()->assertJsonPath('id', $point->id);
        $this->getJson("/api/points/{$private->id}")->assertNotFound();
    }

    // ─── Exclusions ───────────────────────────────────────

    public function test_excludes_already_approved_photos(): void
    {
        $this->createPendingPhoto([
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
        ]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk()
            ->assertJsonCount(0, 'photos.data')
            ->assertJsonPath('stats.total_pending', 0);
    }

    public function test_excludes_private_photos(): void
    {
        Photo::factory()->create([
            'user_id' => $this->regularUser->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'is_public' => false,
            'verified' => VerificationStatus::VERIFIED->value,
            'summary' => json_encode(['smoking' => ['cigarette_butt' => 1]]),
        ]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk()
            ->assertJsonCount(0, 'photos.data');
    }

    public function test_excludes_untagged_photos(): void
    {
        Photo::factory()->create([
            'user_id' => $this->regularUser->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'is_public' => true,
            'verified' => VerificationStatus::UNVERIFIED->value,
            'summary' => null,
        ]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk()
            ->assertJsonCount(0, 'photos.data');
    }

    public function test_excludes_soft_deleted_photos(): void
    {
        $photo = $this->createPendingPhoto();
        $photo->delete(); // soft delete

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos');

        $response->assertOk()
            ->assertJsonCount(0, 'photos.data');
    }

    // ─── Filters ──────────────────────────────────────────

    public function test_state_and_user_filters_apply_before_pagination_and_keep_labels_after_review(): void
    {
        $other = State::factory()->create(['country_id' => $this->country->id]);
        $matching = ['created_at' => '2026-03-01 23:59:59'];
        $first = $this->createPendingPhoto($matching);
        $second = $this->createPendingPhoto($matching);
        $this->createPendingPhoto($matching + ['state_id' => $other->id]);
        $this->createPendingPhoto($matching + ['user_id' => User::factory()->create()->id]);
        $this->createPendingPhoto(['created_at' => '2026-03-02 00:00:00']);

        $url = '/api/admin/photos?'.http_build_query([
            'country_id' => $this->country->id, 'state_id' => $this->state->id,
            'user_id' => $this->regularUser->id, 'per_page' => 1,
            'date_from' => '2026-03-01', 'date_to' => '2026-03-01',
        ]);
        $this->actingAsAdmin($this->admin)->getJson($url.'&page=2')->assertOk()
            ->assertJsonPath('photos.total', 2)
            ->assertJsonPath('photos.data.0.id', $second->id)
            ->assertJsonPath('photos.data.0.user_pending', 4)
            ->assertJsonPath('stats.total_pending', 5);

        $first->delete();
        $second->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('photos.total', 0)
            ->assertJsonPath('filter_context.country.country', 'Ireland')
            ->assertJsonPath('filter_context.state.state', 'Cork')
            ->assertJsonPath('filter_context.user.username', $this->regularUser->username)
            ->assertJsonMissingPath('filter_context.user.email');
    }

    public function test_queue_refuses_invalid_or_incompatible_filters(): void
    {
        $this->actingAsAdmin($this->admin);
        foreach ([
            'state_id='.$this->state->id,
            'country_id='.$this->countryB->id.'&state_id='.$this->state->id,
            'country_id='.$this->country->id.'&state_id=999999',
            'country_id=999999', 'user_id=0', 'photo_id=invalid',
            'date_from=2026-04-02&date_to=2026-04-01',
        ] as $query) {
            $this->getJson('/api/admin/photos?'.$query)->assertUnprocessable();
        }
    }

    public function test_review_overview_counts_only_eligible_photos_and_uses_utc_age_boundaries(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 18)->setTime(12, 0));
        foreach ([0, 1, 6, 7, 29, 30, 89, 90] as $days) {
            $this->createPendingPhoto(['created_at' => now('UTC')->subDays($days)->startOfDay()]);
        }
        $this->createPendingPhoto([
            'country_id' => $this->countryB->id, 'user_id' => $this->admin->id,
            'created_at' => '2026-12-17 23:59:59', 'verified' => VerificationStatus::UNVERIFIED,
        ]);
        $this->createPendingPhoto(['is_public' => false]);
        $this->createPendingPhoto(['summary' => null]);
        $this->createPendingPhoto(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $this->createPendingPhoto()->delete();

        $result = $this->actingAsAdmin($this->admin)->getJson('/api/admin/review-overview')
            ->assertOk()->assertJsonPath('total_pending', 9)->assertJsonPath('total', 9)
            ->assertJsonPath('people', 2)->assertJsonPath('ages.1.date_from', '2026-12-12')
            ->assertJsonPath('ages.1.date_to', '2026-12-17')
            ->assertJsonPath('contributors.0.id', $this->regularUser->id)
            ->assertJsonMissingPath('contributors.0.email')
            ->assertJsonPath('locations.0.name', 'Ireland')->json();
        $this->assertSame([1, 3, 2, 2, 1], array_column($result['ages'], 'total'));
        $this->assertEquals([1, 8], array_column($result['bands'], 'total'));

        $this->getJson('/api/admin/review-overview?country_id='.$this->countryB->id)
            ->assertOk()->assertJsonPath('locations.0.id', null)->assertJsonPath('locations.0.total', 1);
    }

    public function test_overview_selection_agrees_with_queue_and_preserves_global_backlog_bands(): void
    {
        $photo = $this->createPendingPhoto();
        $this->createPendingPhoto(['country_id' => $this->countryB->id]);
        $query = '?country_id='.$photo->country_id.'&state_id='.$photo->state_id.'&user_id='.$photo->user_id;
        $matches = $this->actingAsAdmin($this->admin)->getJson('/api/admin/photos'.$query)->json('photos.total');
        $this->getJson('/api/admin/review-overview'.$query)
            ->assertOk()->assertJsonPath('total', $matches)->assertJsonPath('total_pending', 2)
            ->assertJsonPath('bands.0.minimum', 2)->assertJsonPath('locations.0.name', 'Cork');
        $this->getJson('/api/admin/review-overview?state_id='.$photo->state_id)->assertUnprocessable();
    }

    public function test_overview_requires_admin_and_handles_an_empty_queue(): void
    {
        $url = '/api/admin/review-overview';
        $this->actingAs($this->regularUser)->getJson($url)->assertForbidden();
        Role::firstOrCreate(['name' => 'helper', 'guard_name' => 'web']);
        $this->regularUser->assignRole('helper');
        $this->actingAs($this->regularUser)->getJson($url)->assertForbidden();
        $this->actingAsAdmin($this->admin)->getJson($url)->assertOk()
            ->assertJsonPath('total', 0)->assertJsonPath('people', 0)
            ->assertJsonPath('locations', [])->assertJsonPath('contributors', []);
    }

    public function test_filter_by_country_id(): void
    {
        $this->createPendingPhoto(['country_id' => $this->country->id]);
        $this->createPendingPhoto(['country_id' => $this->countryB->id]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos?country_id=' . $this->country->id);

        $response->assertOk()
            ->assertJsonCount(1, 'photos.data');
    }

    public function test_filter_by_photo_id(): void
    {
        $photo = $this->createPendingPhoto();
        $this->createPendingPhoto();

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos?photo_id=' . $photo->id);

        $response->assertOk()
            ->assertJsonCount(1, 'photos.data')
            ->assertJsonPath('photos.data.0.id', $photo->id);
    }

    public function test_filter_by_date_range(): void
    {
        $this->createPendingPhoto(['created_at' => '2025-01-15 12:00:00']);
        $this->createPendingPhoto(['created_at' => '2025-06-15 12:00:00']);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos?date_from=2025-06-01&date_to=2025-07-01');

        $response->assertOk()
            ->assertJsonCount(1, 'photos.data');
    }

    // ─── Pagination ───────────────────────────────────────

    public function test_pagination_works(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->createPendingPhoto();
        }

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos?per_page=2&page=1');

        $response->assertOk()
            ->assertJsonCount(2, 'photos.data')
            ->assertJsonPath('photos.last_page', 3)
            ->assertJsonPath('photos.total', 5);

        // Page 2
        $page2 = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/photos?per_page=2&page=2');

        $page2->assertOk()
            ->assertJsonCount(2, 'photos.data');
    }

    // ─── Auth ─────────────────────────────────────────────

    public function test_non_admin_is_forbidden(): void
    {
        $this->actingAs($this->regularUser)
            ->getJson('/api/admin/photos')
            ->assertForbidden();
    }

    public function test_inclusive_utc_date_and_stable_order_across_page_boundaries(): void
    {
        $late = $this->createPendingPhoto(['created_at' => '2024-02-29 23:59:59']);
        $this->createPendingPhoto(['created_at' => '2024-03-01 00:00:00']);
        $this->createPendingPhoto(['created_at' => '2024-02-28 23:59:59']);
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->createPendingPhoto(['created_at' => '2024-02-29 00:00:00'])->id;
        }
        $ids[] = $late->id;

        $this->actingAsAdmin($this->admin);
        foreach (array_chunk($ids, 2) as $page => $expected) {
            $rows = $this->getJson('/api/admin/photos?date_from=2024-02-29&date_to=2024-02-29&per_page=2&page='.($page + 1))
                ->assertOk()->assertJsonPath('photos.total', 6)
                ->assertJsonPath('reviewer_id', $this->admin->id)->json('photos.data');
            $this->assertSame($expected, array_column($rows, 'id'));
        }
        $this->getJson('/api/admin/photos?date_to=2025-02-29')->assertUnprocessable();
    }

    public function test_revision_conflict_distinguishes_a_photo_that_left_the_queue_from_an_edit(): void
    {
        $photo = $this->createPendingPhoto();
        $revision = $this->actingAsAdmin($this->admin)->getJson("/api/admin/photos?photo_id={$photo->id}")
            ->json('photos.data.0.revision');
        $payload = ['photoId' => $photo->id, 'revision' => $revision,
            'tags' => [['custom' => true, 'key' => 'edited', 'quantity' => 1]]];
        $photo->photoTags()->update(['quantity' => 7]);
        $this->postJson('/api/admin/contentsupdatedelete', $payload)
            ->assertConflict()->assertJsonMissingPath('code');

        $photo->update(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $this->postJson('/api/admin/contentsupdatedelete', $payload)
            ->assertConflict()->assertJsonPath('code', 'photo_left_queue');
        $this->assertSame(7, $photo->photoTags()->sole()->quantity);
        $photo->delete();
        $this->postJson('/api/admin/contentsupdatedelete', $payload)
            ->assertConflict()->assertJsonPath('code', 'photo_left_queue');
    }

    public function test_changed_observation_blocks_both_approval_and_replacement(): void
    {
        $photo = $this->createPendingPhoto();
        $revision = $this->actingAsAdmin($this->admin)->getJson('/api/admin/photos')
            ->assertOk()->json('photos.data.0.revision');
        $photo->photoTags()->update(['quantity' => 9]);
        foreach (['verify', 'contentsupdatedelete'] as $action) {
            $this->postJson('/api/admin/'.$action, [
                'photoId' => $photo->id, 'revision' => $revision,
                'tags' => [['custom' => true, 'key' => 'update', 'quantity' => 1]],
            ])->assertConflict();
        }
        $this->assertSame(9, $photo->photoTags()->sole()->quantity);
        $this->assertSame(VerificationStatus::VERIFIED, $photo->fresh()->verified);
    }

    public function test_invalid_replacements_leave_original_tags_and_status_intact(): void
    {
        $photo = $this->createPendingPhoto();
        $original = $photo->photoTags()->sole();
        $this->actingAsAdmin($this->admin);
        $valid = ['category_litter_object_id' => $original->category_litter_object_id, 'quantity' => 1];
        foreach ([
            [], ['brand_only' => true], ['material_only' => true, 'material' => ['id' => -1]],
            ['custom' => true, 'key' => '<i></i>'], ['object' => 'unknown-object'],
            ['quantity' => 0] + $valid, ['picked_up' => 'unknown'] + $valid,
            ['brands' => [['id' => -1, 'quantity' => 3]]] + $valid,
            ['materials' => [-1]] + $valid, ['custom_tags' => ['<br>']] + $valid,
            ['custom' => true, 'key' => 'conflicting primary'] + $valid,
        ] as $invalid) {
            $this->postJson('/api/admin/contentsupdatedelete', [
                'photoId' => $photo->id, 'tags' => [$valid, $invalid + ['quantity' => 1]],
            ])->assertUnprocessable();
            $this->assertSame($original->id, $photo->photoTags()->sole()->id);
            $this->assertSame(VerificationStatus::VERIFIED, $photo->fresh()->verified);
        }
    }
}
