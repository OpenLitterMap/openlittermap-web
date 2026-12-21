<?php

namespace Tests\Feature\Map;

use App\Enums\VerificationStatus;
use App\Events\SchoolDataApproved;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use App\Services\Points\PublicMapCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PublicMapCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function pointsUrl(): string
    {
        return '/api/points?' . http_build_query([
            'zoom' => 17,
            'bbox' => ['left' => 4.400, 'bottom' => 52.140, 'right' => 4.440, 'top' => 52.150],
        ]);
    }

    private function publicPhoto(array $overrides = []): Photo
    {
        $photo = Photo::factory()->create(array_merge([
            'is_public' => true,
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
            'lat' => 52.145,
            'lon' => 4.420,
            'summary' => ['tags' => [['quantity' => 1, 'picked_up' => true]]],
        ], $overrides));

        DB::statement('UPDATE photos SET geom = ST_SRID(POINT(lon, lat), 4326) WHERE id = ?', [$photo->id]);

        return $photo;
    }

    public function test_the_first_invalidation_changes_the_version(): void
    {
        $before = PublicMapCache::version();

        PublicMapCache::invalidate();

        $this->assertSame($before + 1, PublicMapCache::version());
    }

    public function test_a_photo_made_private_leaves_the_cached_points_response(): void
    {
        $photo = $this->publicPhoto();
        $this->assertCount(1, $this->getJson($this->pointsUrl())->json('features'));

        $photo->update(['is_public' => false]);

        $this->assertCount(0, $this->getJson($this->pointsUrl())->json('features'));
    }

    public function test_withdrawn_verification_hides_cached_tags(): void
    {
        $photo = $this->publicPhoto();
        $this->assertNotNull($this->getJson($this->pointsUrl())->json('features.0.properties.summary'));

        $photo->update(['verified' => VerificationStatus::UNVERIFIED->value]);

        $this->assertNull($this->getJson($this->pointsUrl())->json('features.0.properties.summary'));
    }

    public function test_a_soft_deleted_photo_leaves_the_cached_points_response(): void
    {
        $photo = $this->publicPhoto();
        $this->assertCount(1, $this->getJson($this->pointsUrl())->json('features'));

        $photo->delete();

        $this->assertCount(0, $this->getJson($this->pointsUrl())->json('features'));
    }

    public function test_a_force_deleted_photo_leaves_the_cached_points_response(): void
    {
        $photo = $this->publicPhoto();
        $this->assertCount(1, $this->getJson($this->pointsUrl())->json('features'));

        $photo->forceDelete();

        $this->assertCount(0, $this->getJson($this->pointsUrl())->json('features'));
    }

    public function test_a_teacher_revoke_invalidates_the_cache(): void
    {
        Event::fake([TagsVerifiedByAdmin::class, SchoolDataApproved::class]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $schoolType = TeamType::firstOrCreate(['team' => 'school'], ['team' => 'school']);
        $teacher = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'school_manager', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'manage school team', 'guard_name' => 'web']);
        $role->givePermissionTo('manage school team');
        $teacher->assignRole('school_manager');

        $team = Team::factory()->create(['type_id' => $schoolType->id, 'leader' => $teacher->id, 'safeguarding' => true]);
        $team->users()->attach($teacher->id);
        $student = User::factory()->create();
        $team->users()->attach($student->id);

        $photo = Photo::factory()->create([
            'user_id' => $student->id,
            'team_id' => $team->id,
            'verified' => VerificationStatus::VERIFIED->value,
        ]);
        $photo->update([
            'is_public' => true,
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
            'team_approved_at' => now(),
            'team_approved_by' => $teacher->id,
        ]);

        $before = PublicMapCache::version();

        $this->actingAs($teacher)
            ->postJson('/api/teams/photos/revoke', ['team_id' => $team->id, 'photo_ids' => [$photo->id]])
            ->assertOk()
            ->assertJsonPath('revoked_count', 1);

        $this->assertGreaterThan($before, PublicMapCache::version());
    }

    public function test_a_photo_made_private_leaves_the_cached_stats_response(): void
    {
        $photo = $this->publicPhoto();
        $url = '/api/points/stats?' . http_build_query([
            'zoom' => 17,
            'bbox' => ['left' => 4.400, 'bottom' => 52.140, 'right' => 4.440, 'top' => 52.150],
        ]);
        $this->assertSame(1, $this->getJson($url)->json('data.counts.photos'));

        $photo->update(['is_public' => false]);

        $this->assertSame(0, $this->getJson($url)->json('data.counts.photos'));
    }

    public function test_the_version_changes_only_after_the_surrounding_transaction_commits(): void
    {
        $photo = $this->publicPhoto();
        $before = PublicMapCache::version();
        $duringTransaction = null;

        DB::transaction(function () use ($photo, &$duringTransaction) {
            $photo->update(['is_public' => false]);
            $duringTransaction = PublicMapCache::version();
        });

        $this->assertSame($before, $duringTransaction);
        $this->assertGreaterThan($before, PublicMapCache::version());
    }

    public function test_uploads_and_approvals_do_not_invalidate_the_cache(): void
    {
        $before = PublicMapCache::version();

        $photo = Photo::factory()->create([
            'is_public' => true,
            'verified' => VerificationStatus::UNVERIFIED->value,
            'lat' => 52.145,
            'lon' => 4.420,
        ]);
        $photo->update(['verified' => VerificationStatus::ADMIN_APPROVED->value]);

        $this->assertSame($before, PublicMapCache::version());
    }
}
