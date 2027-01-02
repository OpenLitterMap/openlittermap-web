<?php

namespace Tests\Feature\Teams;

use App\Enums\VerificationStatus;
use App\Events\SchoolDataApproved;
use App\Events\TagsVerifiedByAdmin;
use App\Jobs\EvaluateUserAchievements;
use App\Listeners\Metrics\ProcessPhotoMetrics;
use App\Models\Litter\Tags\Category;
use App\Models\Litter\Tags\LitterObject;
use App\Models\Litter\Tags\PhotoTag;
use App\Models\Location\Country;
use App\Models\Location\State;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * End-to-end integration test for the school approval pipeline.
 *
 * Validates the FULL flow:
 *   Student tags photo on non-trusted school team
 *   → summary generated
 *   → teacher approves
 *   → TagsVerifiedByAdmin fires
 *   → MetricsService processes
 *   → location totals increase
 *   → photo appears on public map
 *
 * This is the one test that proves the entire architecture works.
 * Each piece can work in isolation; this test proves the pipeline
 * is connected end-to-end.
 */
class SchoolApprovalPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;
    protected User $student;
    protected Team $schoolTeam;
    protected Country $country;
    protected State $state;
    protected Category $smokingCategory;
    protected Category $foodCategory;
    protected LitterObject $cigaretteButt;
    protected LitterObject $wrapper;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Location data
        $this->country = Country::factory()->create(['shortcode' => 'IE', 'country' => 'Ireland']);
        $this->state = State::factory()->create([
            'country_id' => $this->country->id,
            'state' => 'Cork',
        ]);

        // Tag taxonomy
        $this->smokingCategory = Category::firstOrCreate(['key' => 'smoking']);
        $this->foodCategory = Category::firstOrCreate(['key' => 'food']);
        $this->cigaretteButt = LitterObject::firstOrCreate(['key' => 'cigarette_butt']);
        $this->wrapper = LitterObject::firstOrCreate(['key' => 'wrapper']);

        // Category-object pivot associations (required for API tagging)
        $this->smokingCategory->litterObjects()->syncWithoutDetaching([$this->cigaretteButt->id]);
        $this->foodCategory->litterObjects()->syncWithoutDetaching([$this->wrapper->id]);

        // School team type
        $schoolType = TeamType::firstOrCreate(
            ['team' => 'school'],
            ['team' => 'school']
        );

        // Teacher
        $this->teacher = User::factory()->create(['name' => 'Ms. Murphy']);
        $role = Role::firstOrCreate(['name' => 'school_manager', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'manage school team', 'guard_name' => 'web']);
        $role->givePermissionTo('manage school team');
        $this->teacher->assignRole('school_manager');

        // School team — NOT trusted (critical invariant)
        $this->schoolTeam = Team::factory()->create([
            'type_id' => $schoolType->id,
            'leader' => $this->teacher->id,
            'safeguarding' => true,
            // is_trusted must be false for school teams
        ]);

        $this->schoolTeam->users()->attach($this->teacher->id);

        // Student
        $this->student = User::factory()->create(['name' => 'Alice Student']);
        $this->schoolTeam->users()->attach($this->student->id);
    }

    /**
     * STEP 1: Student tags a photo → summary generated, photo private.
     */
    public function test_step1_student_tags_photo_and_it_stays_private(): void
    {
        $photo = Photo::factory()->create([
            'user_id' => $this->student->id,
            'team_id' => $this->schoolTeam->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'lat' => 51.8979,
            'lon' => -8.4706,
        ]);

        // Simulate tagging via API
        $response = $this->actingAs($this->student)
            ->postJson('/api/v3/tags', [
                'photo_id' => $photo->id,
                'tags' => [
                    ['category' => 'smoking', 'object' => 'cigarette_butt', 'quantity' => 3, 'picked_up' => true],
                    ['category' => 'food', 'object' => 'wrapper', 'quantity' => 2, 'picked_up' => false],
                ],
            ]);

        $response->assertOk();

        $photo->refresh();

        // Summary must exist (generated regardless of trust level)
        $this->assertNotNull($photo->summary, 'Summary must be generated even for non-trusted teams');

        // XP must be calculated
        $this->assertNotNull($photo->xp, 'XP must be calculated even for non-trusted teams');

        // Photo stays private (school team)
        $this->assertFalse((bool) $photo->is_public, 'School team photo must be private');

        // Verified = 1 (tagged, not admin approved)
        $verifiedValue = $photo->verified instanceof VerificationStatus
            ? $photo->verified->value
            : (int) $photo->verified;
        $this->assertLessThan(
            VerificationStatus::ADMIN_APPROVED->value,
            $verifiedValue,
            'Photo should NOT be admin approved before teacher review'
        );

        // Tags created
        $this->assertEquals(2, $photo->photoTags()->count());
        $this->assertEquals(5, $photo->total_tags);
    }

    /**
     * STEP 2: Photo does NOT appear in public points API.
     */
    public function test_step2_private_photo_excluded_from_points_api(): void
    {
        $photo = $this->createTaggedSchoolPhoto();

        // Public scope should exclude it
        $publicCount = Photo::public()
            ->where('verified', '>=', VerificationStatus::ADMIN_APPROVED->value)
            ->count();

        $this->assertEquals(0, $publicCount, 'Private school photo must not appear in public queries');
    }

    /**
     * STEP 3: TagsVerifiedByAdmin does NOT fire for non-trusted team.
     *
     * This proves no MetricsService processing happens before approval.
     * Aggregate data does not leak.
     */
    public function test_step3_metrics_not_triggered_before_approval(): void
    {
        Event::fake([TagsVerifiedByAdmin::class]);

        $photo = Photo::factory()->create([
            'user_id' => $this->student->id,
            'team_id' => $this->schoolTeam->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
        ]);

        // Tag the photo
        $this->actingAs($this->student)
            ->postJson('/api/v3/tags', [
                'photo_id' => $photo->id,
                'tags' => [
                    ['category' => 'smoking', 'object' => 'cigarette_butt', 'quantity' => 1],
                ],
            ]);

        // TagsVerifiedByAdmin should NOT fire (team is not trusted)
        Event::assertNotDispatched(TagsVerifiedByAdmin::class);
    }

    public function test_clearing_pending_school_tags_does_not_award_upload_xp(): void
    {
        $photo = $this->createTaggedSchoolPhoto();
        $before = $this->student->fresh()->xp;
        $this->actingAs($this->student)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id, 'tags' => [],
        ])->assertOk();

        $this->assertNull($photo->fresh()->processed_at);
        $this->assertSame($before, $this->student->fresh()->xp);
    }

    /**
     * STEP 4: Teacher approves → photo becomes public, metrics fire.
     */
    public function test_step4_approval_triggers_metrics_and_publishes(): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);

        $photo = $this->createTaggedSchoolPhoto();

        // Teacher approves
        $response = $this->actingAs($this->teacher)
            ->postJson('/api/teams/photos/approve', [
                'team_id' => $this->schoolTeam->id,
                'photo_ids' => [$photo->id],
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('approved_count', 1);

        $photo->refresh();

        // Photo is now public
        $this->assertTrue((bool) $photo->is_public, 'Photo must be public after approval');

        // Verified upgraded to ADMIN_APPROVED
        $verifiedValue = $photo->verified instanceof VerificationStatus
            ? $photo->verified->value
            : (int) $photo->verified;
        $this->assertSame(
            VerificationStatus::ADMIN_APPROVED->value,
            $verifiedValue,
            'Photo must be ADMIN_APPROVED after teacher approval'
        );

        // Approval metadata set
        $this->assertNotNull($photo->team_approved_at);
        $this->assertNotNull($photo->tile_key);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key]);
        $this->assertEquals($this->teacher->id, $photo->team_approved_by);

        // TagsVerifiedByAdmin fires → MetricsService processes
        Event::assertDispatched(TagsVerifiedByAdmin::class, function ($event) use ($photo) {
            return $event->photo_id === $photo->id
                && $event->user_id === $photo->user_id
                && $event->country_id === $this->country->id
                && $event->state_id === $this->state->id
                && $event->team_id === $this->schoolTeam->id;
        });

        // SchoolDataApproved fires → notifications
        Event::assertDispatched(SchoolDataApproved::class, function ($event) {
            return $event->team->id === $this->schoolTeam->id
                && $event->photoCount === 1;
        });
    }

    /**
     * STEP 5: After approval, photo appears in public points API.
     */
    public function test_step5_approved_photo_visible_in_points_api(): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);

        $photo = $this->createTaggedSchoolPhoto();

        // Before approval: not visible
        $this->assertEquals(0, Photo::public()
            ->where('verified', '>=', VerificationStatus::ADMIN_APPROVED->value)
            ->count());

        // Approve
        $this->actingAs($this->teacher)
            ->postJson('/api/teams/photos/approve', [
                'team_id' => $this->schoolTeam->id,
                'photo_ids' => [$photo->id],
            ]);

        // After approval: visible
        $publicPhotos = Photo::public()
            ->where('verified', '>=', VerificationStatus::ADMIN_APPROVED->value)
            ->get();

        $this->assertCount(1, $publicPhotos);
        $this->assertEquals($photo->id, $publicPhotos->first()->id);
    }

    /**
     * STEP 6: Approving the same photo twice is idempotent.
     */
    public function test_step6_double_approval_is_idempotent(): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);

        $photo = $this->createTaggedSchoolPhoto();

        // First approval
        $this->actingAs($this->teacher)
            ->postJson('/api/teams/photos/approve', [
                'team_id' => $this->schoolTeam->id,
                'photo_ids' => [$photo->id],
            ])
            ->assertJsonPath('approved_count', 1);

        Event::assertDispatched(TagsVerifiedByAdmin::class, 1);

        // Second approval — same photo
        $this->actingAs($this->teacher)
            ->postJson('/api/teams/photos/approve', [
                'team_id' => $this->schoolTeam->id,
                'photo_ids' => [$photo->id],
            ])
            ->assertJsonPath('approved_count', 0);

        // TagsVerifiedByAdmin should NOT fire again
        // (still only 1 total, not 2)
        Event::assertDispatched(TagsVerifiedByAdmin::class, 1);
    }

    /**
     * STEP 7: Safeguarding — student names masked in photo list.
     */
    public function test_step7_student_names_masked_in_team_photo_list(): void
    {
        $this->createTaggedSchoolPhoto();

        // Student sees masked names
        $response = $this->actingAs($this->student)
            ->getJson('/api/teams/photos?team_id=' . $this->schoolTeam->id);

        $response->assertOk();
        $photos = $response->json('photos.data');

        foreach ($photos as $photo) {
            if ($photo['user_id'] !== $this->teacher->id) {
                $this->assertStringStartsWith('Student', $photo['user']['name']);
                $this->assertNull($photo['user']['username']);
            }
        }
    }

    public function test_teacher_saves_only_the_selected_photo_without_changing_approval(): void
    {
        Event::fake([SchoolDataApproved::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $photo = $this->createTaggedSchoolPhoto();
        $this->actingAs($this->teacher);
        $url = "/api/teams/photos/{$photo->id}/tags";
        $list = "/api/teams/photos?team_id={$this->schoolTeam->id}&status=all";
        $payload = [
            'revision' => $this->getJson($list)->assertOk()->json('photos.data.0.revision'),
            'tags' => [[
                'category_litter_object_id' => $this->getCloId($this->foodCategory->id, $this->wrapper->id),
                'quantity' => 2, 'picked_up' => null,
            ]],
        ];

        $this->patchJson($url, $payload)->assertOk();
        $this->assertFalse($photo->refresh()->is_public);
        $this->assertNull($photo->team_approved_at);
        $this->assertNull($photo->processed_at);

        $this->postJson('/api/teams/photos/approve', [
            'team_id' => $this->schoolTeam->id, 'photo_ids' => [$photo->id],
        ])->assertOk()->assertJsonPath('approved_count', 1);
        $approvedAt = $photo->refresh()->team_approved_at;
        $before = $this->student->fresh()->xp;
        $payload['revision'] = $this->getJson($list)->assertOk()->json('photos.data.0.revision');
        $payload['tags'][0]['quantity'] = 5;
        $this->patchJson($url, $payload)->assertOk();
        $this->patchJson($url, $payload)->assertConflict();
        $stale = ['team_id' => $this->schoolTeam->id, 'revision' => $payload['revision']];
        $this->postJson('/api/teams/photos/revoke', $stale + ['photo_ids' => [$photo->id]])->assertConflict();
        $this->deleteJson("/api/teams/photos/{$photo->id}", $stale)->assertConflict();
        $this->assertTrue($photo->refresh()->is_public);
        $this->assertEquals($approvedAt, $photo->team_approved_at);
        $this->assertSame($this->teacher->id, $photo->team_approved_by);
        $this->assertNull($photo->photoTags()->sole()->picked_up);
        $this->assertEquals($before + 3, $this->student->fresh()->xp);
        Event::assertDispatchedTimes(SchoolDataApproved::class, 1);

        $revision = $this->getJson($list)->assertOk()->json('photos.data.0.revision');
        $this->postJson('/api/teams/photos/revoke', [
            'team_id' => $this->schoolTeam->id, 'photo_ids' => [$photo->id], 'revision' => $revision,
        ])->assertOk()->assertJsonPath('revoked_count', 1);
        $this->actingAs($this->student)->putJson('/api/v3/tags', [
            'photo_id' => $photo->id, 'tags' => [],
        ])->assertOk();
        $this->assertFalse($photo->refresh()->is_public);
        $this->assertNull($photo->summary);
    }

    public function test_delayed_approval_event_cannot_restore_revoked_school_metrics(): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $photo = $this->createTaggedSchoolPhoto();
        $body = ['team_id' => $this->schoolTeam->id, 'photo_ids' => [$photo->id]];
        $this->actingAs($this->teacher)->postJson('/api/teams/photos/approve', $body)
            ->assertOk()->assertJsonPath('approved_count', 1);
        $tile = $photo->refresh()->tile_key;
        DB::table('dirty_tiles')->where('tile_key', $tile)->delete();
        $this->postJson('/api/teams/photos/revoke', $body)->assertOk()->assertJsonPath('revoked_count', 1);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $tile]);

        $event = Event::dispatched(TagsVerifiedByAdmin::class)->sole()[0];
        app(ProcessPhotoMetrics::class)->handle($event);
        $this->assertNull($photo->refresh()->processed_at);
        Bus::assertNotDispatched(EvaluateUserAchievements::class);
    }

    // ── Helper ────────────────────────────────────────

    /**
     * Create a tagged school photo (simulates student upload + tag).
     * Summary and XP are set manually to avoid dependency on AddTagsToPhotoAction
     * internals — the unit tests for that action validate the summary generation.
     */
    protected function createTaggedSchoolPhoto(): Photo
    {
        $photo = Photo::factory()->create([
            'user_id' => $this->student->id,
            'team_id' => $this->schoolTeam->id,
            'country_id' => $this->country->id,
            'state_id' => $this->state->id,
            'city_id' => null,
            'lat' => 51.8979,
            'lon' => -8.4706,
            'is_public' => false,
            'verified' => VerificationStatus::VERIFIED->value,
            'total_tags' => 5,
            'summary' => json_encode([
                'smoking' => ['cigarette_butt' => 3],
                'food' => ['wrapper' => 2],
            ]),
            'xp' => 8,
        ]);

        // Create the actual tag records
        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($this->smokingCategory->id, $this->cigaretteButt->id),
            'category_id' => $this->smokingCategory->id,
            'litter_object_id' => $this->cigaretteButt->id,
            'quantity' => 3,
            'picked_up' => true,
        ]);

        PhotoTag::create([
            'photo_id' => $photo->id,
            'category_litter_object_id' => $this->getCloId($this->foodCategory->id, $this->wrapper->id),
            'category_id' => $this->foodCategory->id,
            'litter_object_id' => $this->wrapper->id,
            'quantity' => 2,
            'picked_up' => false,
        ]);

        return $photo;
    }

    public static function trustLevels(): array
    {
        return ['trusted' => [false], 'untrusted' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trustLevels')]
    public function test_school_review_precedes_trust_on_tag_and_replacement(bool $requiresReview): void
    {
        $this->student->update(['verification_required' => $requiresReview]);
        $this->teacher->update(['verification_required' => false]);
        $photo = Photo::factory()->create([
            'user_id' => $this->student->id, 'team_id' => $this->schoolTeam->id,
            'country_id' => $this->country->id, 'state_id' => $this->state->id, 'verified' => 0,
        ]);
        $tags = [['category_litter_object_id' => $this->getCloId($this->smokingCategory->id, $this->cigaretteButt->id), 'quantity' => 1]];
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);
        foreach (['postJson', 'putJson', 'patchJson'] as $method) {
            $teacher = $method === 'patchJson';
            $url = $teacher ? "/api/teams/photos/{$photo->id}/tags" : '/api/v3/tags';
            $tags[0]['quantity']++;
            $this->actingAs($teacher ? $this->teacher : $this->student)
                ->$method($url, ['photo_id' => $photo->id, 'tags' => $tags])->assertOk();
            $photo->refresh();
            $this->assertSame($tags[0]['quantity'], $photo->photoTags()->sole()->quantity);
            $this->assertSame(VerificationStatus::VERIFIED, $photo->verified);
            $this->assertFalse($photo->is_public);
            $this->assertNull($photo->team_approved_at);
            $this->assertNull($photo->processed_at);
            Event::assertNotDispatched(TagsVerifiedByAdmin::class);
            Event::assertNotDispatched(SchoolDataApproved::class);
        }

        $this->postJson('/api/teams/photos/approve', [
            'team_id' => $this->schoolTeam->id, 'photo_ids' => [$photo->id],
        ])->assertOk()->assertJsonPath('approved_count', 1);
        Event::assertDispatchedTimes(TagsVerifiedByAdmin::class, 1);
        $approvedTag = $photo->photoTags()->sole();
        $this->actingAs($this->student);
        $this->getJson("/api/v3/user/photos?id={$photo->id}")->assertOk()
            ->assertJsonPath('photos.0.team_approved_at', $photo->fresh()->team_approved_at->toJSON());
        foreach ([[['custom' => true, 'key' => 'unreviewed']], []] as $replacement) {
            $this->putJson('/api/v3/tags', [
                'photo_id' => $photo->id, 'tags' => $replacement,
            ])->assertForbidden();
        }
        $this->assertSame($approvedTag->id, $photo->photoTags()->sole()->id);
        $photo->refresh();
        $this->assertSame(VerificationStatus::ADMIN_APPROVED, $photo->verified);
        $this->assertTrue($photo->is_public);
        $this->assertSame($this->teacher->id, $photo->team_approved_by);
        Event::assertDispatchedTimes(TagsVerifiedByAdmin::class, 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trustLevels')]
    public function test_community_review_still_uses_personal_trust(bool $requiresReview): void
    {
        Event::fake([TagsVerifiedByAdmin::class]);
        $this->student->update(['verification_required' => $requiresReview]);
        $photo = Photo::factory()->create([
            'user_id' => $this->student->id, 'team_id' => null, 'verified' => 0,
            'country_id' => $this->country->id, 'state_id' => $this->state->id,
        ]);
        foreach (['postJson', 'putJson'] as $method) {
            $this->actingAs($this->student)->$method('/api/v3/tags', [
                'photo_id' => $photo->id,
                'tags' => [['category' => 'smoking', 'object' => 'cigarette_butt', 'quantity' => 1]],
            ])->assertOk();
            $this->assertSame($requiresReview ? VerificationStatus::UNVERIFIED : VerificationStatus::ADMIN_APPROVED, $photo->fresh()->verified);
        }
        Event::assertDispatchedTimes(TagsVerifiedByAdmin::class, 2);
    }

    public function test_trusted_student_only_receives_metrics_achievements_and_rewards_at_teacher_approval(): void
    {
        Event::fake([SchoolDataApproved::class]);
        Bus::fake([EvaluateUserAchievements::class]);
        $this->student->update(['verification_required' => false]);
        $photo = Photo::factory()->create([
            'user_id' => $this->student->id, 'team_id' => $this->schoolTeam->id,
            'country_id' => $this->country->id, 'state_id' => $this->state->id,
        ]);
        $payload = [
            'photo_id' => $photo->id,
            'tags' => [['category' => 'smoking', 'object' => 'cigarette_butt', 'quantity' => 1]],
        ];
        $this->actingAs($this->student)->postJson('/api/v3/tags', $payload)->assertOk();
        $payload['tags'][0]['quantity'] = 3;
        $this->putJson('/api/v3/tags', $payload)->assertOk();
        $this->assertNull($photo->fresh()->processed_at);
        $this->assertSame(0, $this->student->littercoin_progress);
        Bus::assertNotDispatched(EvaluateUserAchievements::class);

        $this->actingAs($this->teacher)->postJson('/api/teams/photos/approve', [
            'team_id' => $this->schoolTeam->id, 'photo_ids' => [$photo->id],
        ])->assertOk()->assertJsonPath('approved_count', 1);
        $photo->refresh();
        $this->assertNotNull($photo->processed_at);
        $this->assertSame(1, $this->student->littercoin_progress);
        Bus::assertDispatchedTimes(EvaluateUserAchievements::class, 1);

        $this->patchJson("/api/teams/photos/{$photo->id}/tags", [
            'tags' => [[
                'category_litter_object_id' => $this->getCloId($this->smokingCategory->id, $this->cigaretteButt->id),
                'quantity' => 5,
            ]],
        ])->assertOk();
        $this->assertNotSame($photo->processed_fp, $photo->fresh()->processed_fp);
        $this->assertSame(1, $this->student->littercoin_progress);
    }
}
