<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Listeners\Metrics\ProcessPhotoMetrics;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Photo;
use App\Models\Users\User;
use App\Services\Metrics\MetricsService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminResetTagsTest extends TestCase
{
    protected User $admin;
    protected User $regularUser;
    protected Country $country;
    protected State $state;
    protected Category $smokingCategory;
    protected LitterObject $cigaretteButt;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->country = Country::factory()->create(['shortcode' => 'IE', 'country' => 'Ireland']);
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

    protected function createTaggedPhoto(): Photo
    {
        $photo = Photo::factory()->create([
            'user_id' => $this->regularUser->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'is_public' => true,
            'verified' => VerificationStatus::VERIFIED->value,
            'verification' => 0.1,
            'total_tags' => 3,
            'summary' => json_encode(['smoking' => ['cigarette_butt' => 3]]),
            'xp' => 3,
        ]);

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

    public function test_admin_can_reset_tags_on_photo(): void
    {
        $photo = $this->createTaggedPhoto();
        $photo->update(['total_brands' => 3, 'result_string' => 'smoking.cigarette_butt 3,']);

        $response = $this->actingAsAdmin($this->admin)
            ->postJson('/api/admin/reset-tags', ['photoId' => $photo->id]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $photo->refresh();

        // Photo state reset
        $this->assertSame(VerificationStatus::UNVERIFIED, $photo->verified);
        $this->assertEquals(0, $photo->verification);
        $this->assertNull($photo->summary);
        $this->assertEquals(0, $photo->xp);
        $this->assertEquals(0, $photo->total_tags);
        $this->assertSame(0, $photo->total_brands);
        $this->assertSame('', $photo->result_string);

        // PhotoTags deleted
        $this->assertEquals(0, PhotoTag::where('photo_id', $photo->id)->count());
    }

    public function test_reset_reverses_metrics_for_processed_photo(): void
    {
        $photo = $this->createTaggedPhoto();

        // Simulate that MetricsService has processed this photo
        $this->regularUser->update(['xp' => 8]);
        $photo->update([
            'processed_at' => now(),
            'processed_fp' => 'abc123',
            'processed_tags' => json_encode([
                'objects' => ['cigarette_butt' => 3],
                'materials' => [],
                'brands' => [],
                'custom_tags' => [],
            ]),
            'processed_xp' => 8,
        ]);

        $response = $this->actingAsAdmin($this->admin)
            ->postJson('/api/admin/reset-tags', ['photoId' => $photo->id]);

        $response->assertOk();

        $photo->refresh();

        // MetricsService::deletePhoto() clears processing columns
        $this->assertNull($photo->processed_at);
        $this->assertNull($photo->processed_fp);
        $this->assertNull($photo->processed_tags);
        $this->assertNull($photo->processed_xp);
        $this->assertEquals(0, $this->regularUser->fresh()->xp);
    }

    public function test_reset_skips_already_admin_approved_photo(): void
    {
        $photo = $this->createTaggedPhoto();
        $photo->update(['verified' => VerificationStatus::ADMIN_APPROVED->value]);

        $response = $this->actingAsAdmin($this->admin)
            ->postJson('/api/admin/reset-tags', ['photoId' => $photo->id]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $photo->refresh();

        // Photo state unchanged — reset was skipped
        $verifiedValue = $photo->verified instanceof VerificationStatus
            ? $photo->verified->value
            : (int) $photo->verified;
        $this->assertEquals(VerificationStatus::ADMIN_APPROVED->value, $verifiedValue);
        $this->assertNotNull($photo->summary);
        $this->assertEquals(1, PhotoTag::where('photo_id', $photo->id)->count());
    }

    public function test_non_admin_cannot_reset_tags(): void
    {
        $photo = $this->createTaggedPhoto();

        $this->actingAs($this->regularUser)
            ->postJson('/api/admin/reset-tags', ['photoId' => $photo->id])
            ->assertForbidden();
    }

    public function test_tagging_metrics_delivered_after_a_reset_do_not_restore_xp(): void
    {
        Event::fake([TagsVerifiedByAdmin::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $owner = User::factory()->create(['xp' => 0, 'verification_required' => true]);
        $photo = Photo::factory()->create(['user_id' => $owner->id, 'verified' => 0, 'summary' => null]);
        app(MetricsService::class)->processPhoto($photo);
        $this->actingAs($owner)->postJson('/api/v3/tags', [
            'photo_id' => $photo->id,
            'tags' => [['custom' => true, 'key' => 'example', 'quantity' => 3]],
        ])->assertOk();
        $queued = Event::dispatched(TagsVerifiedByAdmin::class)->sole()[0];
        $this->actingAsAdmin($this->admin)->postJson('/api/admin/reset-tags', ['photoId' => $photo->id])->assertOk();
        $this->assertSame(0, (int) $owner->fresh()->xp);

        app(ProcessPhotoMetrics::class)->handle($queued);

        $this->assertSame(0, (int) $owner->fresh()->xp);
        $this->assertNull($photo->fresh()->processed_at);
        Bus::assertNotDispatched(EvaluateUserAchievements::class);
    }
}
