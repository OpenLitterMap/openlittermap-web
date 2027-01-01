<?php

namespace Tests\Feature\Map;

use App\Enums\LocationType;
use App\Enums\VerificationStatus;
use App\Events\SchoolDataApproved;
use App\Events\TagsVerifiedByAdmin;
use App\Models\Photo;
use App\Models\Teams\Team;
use App\Models\Teams\TeamType;
use App\Models\Users\User;
use App\Services\Clustering\ClusteringService;
use App\Services\Clustering\PublicClusters;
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

    public function test_a_busy_initialization_lock_cannot_break_public_map_requests(): void
    {
        $this->publicPhoto();
        $lock = Cache::lock('map:public:version:init', 30);
        $this->assertTrue($lock->get());
        try {
            foreach (['/api/clusters?zoom=6', $this->pointsUrl(), str_replace('points?', 'points/stats?', $this->pointsUrl())] as $url) {
                Cache::forget('map:public:version');
                $this->getJson($url)->assertOk();
                $this->assertNotEmpty(Cache::get('map:public:version'));
                $this->assertSame(Cache::get('map:public:version'), PublicMapCache::version());
            }
        } finally {
            $lock->release();
        }
    }

    public function test_snapshot_caches_encoded_geojson_and_etag_without_cell_rows_when_summary_is_disabled(): void
    {
        $this->publicPhoto();
        app(ClusteringService::class)->clusterGlobal(6);
        config(['clustering.map_summary' => false]);
        $url = '/api/clusters?zoom=6';
        $first = $this->getJson($url)->assertOk()->assertJsonCount(1, 'features');
        $etag = $first->headers->get('ETag');
        $snapshot = app(PublicClusters::class)->snapshot(6);
        $this->assertSame(['json', 'etag'], array_keys($snapshot));
        $this->assertSame($first->getContent(), $snapshot['json']);
        $this->assertSame('"'.$snapshot['etag'].'"', $etag);

        // A hit must reuse the encoded response even when the underlying rows change.
        DB::table('clusters')->where('zoom', 6)->delete();
        $this->getJson($url, ['If-None-Match' => $etag])->assertStatus(304);
        $this->assertSame($first->getContent(), $this->getJson($url)->assertOk()->getContent());
        PublicMapCache::invalidate();
        $this->getJson($url, ['If-None-Match' => $etag])->assertOk()->assertJsonCount(0, 'features');
    }

    public function test_summary_cache_expires_and_releases_the_lock_after_a_failed_build(): void
    {
        $attempts = 0;
        $load = function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('Interrupted build');
            }

            return [$attempts];
        };

        try {
            PublicMapCache::summary('world', $load);
            $this->fail('The failed build must not be cached.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Interrupted build', $exception->getMessage());
        }

        $this->assertSame([2], PublicMapCache::summary('world', $load));
        $this->assertSame([2], PublicMapCache::summary('world', $load));
        $this->travel(121)->seconds();
        $this->assertSame([3], PublicMapCache::summary('world', $load));
    }

    public function test_the_first_invalidation_changes_the_version(): void
    {
        $before = PublicMapCache::version();

        PublicMapCache::invalidate();

        $this->assertNotSame($before, PublicMapCache::version());
    }

    public function test_withdrawals_rebuild_centroids_and_remove_singletons_at_both_scales(): void
    {
        $first = $this->publicPhoto(['lon' => 4.421]);
        $second = $this->publicPhoto(['lon' => 4.425]);
        $service = app(ClusteringService::class);
        $service->clusterGlobal(2);
        $service->clusterAllTilesForZoom(16);
        foreach ([2, 16] as $zoom) {
            $response = $this->getJson("/api/clusters?zoom=$zoom")->assertOk()
                ->assertJsonPath('features.0.properties.point_count', 2);
            $etags[$zoom] = $response->headers->get('ETag');
            $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        }

        $first->update(['is_public' => false]);
        foreach ($etags as $zoom => $etag) {
            $feature = $this->getJson("/api/clusters?zoom=$zoom", ['If-None-Match' => $etag])
                ->assertOk()->json('features.0');
            $this->assertEquals(1, $feature['properties']['point_count']);
            $this->assertEqualsWithDelta(4.425, $feature['geometry']['coordinates'][0], 0.00001);
        }

        $second->forceDelete();
        foreach ([2, 16] as $zoom) {
            $this->getJson("/api/clusters?zoom=$zoom")->assertOk()->assertJsonCount(0, 'features');
        }
    }

    public function test_moving_a_photo_removes_the_old_cluster_and_invalidates_the_view(): void
    {
        $photo = $this->publicPhoto();
        $service = app(ClusteringService::class);
        $service->clusterGlobal(2);
        $service->clusterAllTilesForZoom(16);
        $this->getJson($this->pointsUrl())->assertJsonCount(1, 'features');

        $photo->update(['lat' => -33.9, 'lon' => 151.2]);

        $this->getJson($this->pointsUrl())->assertJsonCount(0, 'features');
        $this->assertDatabaseCount('clusters', 0);
        $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key]);
    }

    public function test_a_changed_map_preference_invalidates_public_identity(): void
    {
        $user = User::factory()->create(['show_username_maps' => true]);
        $this->publicPhoto(['user_id' => $user->id]);
        $this->getJson($this->pointsUrl())->assertJsonPath('features.0.properties.username', $user->username);
        $this->actingAs($user)->postJson('/api/settings/privacy/maps/username')->assertOk();
        $this->getJson($this->pointsUrl())->assertJsonPath('features.0.properties.username', null);
    }

    public function test_committed_save_and_delete_invalidate_even_if_the_refresh_throws(): void
    {
        $first = $this->publicPhoto();
        $second = $this->publicPhoto();
        DB::table('dirty_tiles')->delete();
        $this->getJson($this->pointsUrl())->assertJsonCount(2, 'features');
        $this->partialMock(ClusteringService::class, function ($mock): void {
            $mock->shouldReceive('refreshWithdrawnLocations')->twice()
                ->andThrow(new \RuntimeException('simulated cluster failure'));
        });

        foreach ([$first, $second] as $i => $photo) {
            $before = PublicMapCache::version();
            try {
                $i === 0 ? $photo->update(['is_public' => false]) : $photo->forceDelete();
                $this->fail('Refresh exception was swallowed');
            } catch (\RuntimeException $error) {
                $this->assertSame('simulated cluster failure', $error->getMessage());
            }
            $this->assertNotSame($before, PublicMapCache::version());
            $this->assertDatabaseHas('dirty_tiles', ['tile_key' => $photo->tile_key]);
            $this->getJson($this->pointsUrl())->assertJsonCount(1 - $i, 'features');
        }
    }

    public function test_failed_rebuilds_restore_the_previous_rows_and_visibility(): void
    {
        $photo = $this->publicPhoto();
        $service = app(ClusteringService::class);
        $service->clusterGlobal(2);
        $service->clusterAllTilesForZoom(16);
        $before = PublicMapCache::version();
        $this->withoutExceptionHandling();
        $this->actingAs($photo->user);

        // Fail after the DELETE to exercise real database rollback for each writer.
        $armed = false;
        DB::listen(static function ($event) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($event->sql), 'delete from `clusters`')) {
                $armed = false;
                throw new \RuntimeException('interrupted replacement');
            }
        });
        foreach ([
            fn () => $service->clusterGlobal(2),
            fn () => $service->clusterAllTilesForZoom(16),
            fn () => $service->clusterTile($photo->tile_key),
            fn () => $this->patchJson("/api/v3/photos/{$photo->id}/visibility", ['is_public' => false]),
        ] as $write) {
            $armed = true;
            try {
                $write();
                $this->fail('Expected an interrupted cluster replacement');
            } catch (\RuntimeException $error) {
                $this->assertSame('interrupted replacement', $error->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertDatabaseCount('clusters', 2);
            $this->assertTrue($photo->fresh()->is_public);
            $this->assertSame($before, PublicMapCache::version());
        }
    }

    public function test_enabling_safeguarding_masks_already_cached_points(): void
    {
        $team = Team::factory()->create(['safeguarding' => false]);
        $user = User::factory()->create(['show_username_maps' => true]);
        $this->publicPhoto(['user_id' => $user->id, 'team_id' => $team->id]);
        $this->getJson($this->pointsUrl())->assertJsonPath('features.0.properties.username', $user->username);
        $team->update(['safeguarding' => true]);
        $this->getJson($this->pointsUrl())->assertJsonPath('features.0.properties.username', null);
    }

    public function test_a_photo_link_revalidates_the_cached_empty_view_and_stats(): void
    {
        $url = $this->pointsUrl();
        $stats = str_replace('/points?', '/points/stats?', $url);
        $this->getJson($url)->assertJsonCount(0, 'features');
        $this->getJson($stats)->assertJsonPath('data.counts.photos', 0);
        $photo = $this->publicPhoto(['verified' => 0]);

        $this->getJson($url)->assertJsonCount(0, 'features');
        $headers = ['Cache-Control' => 'no-cache'];
        $this->getJson($url, $headers)->assertJsonPath('features.0.properties.id', $photo->id);
        $this->getJson($stats, $headers)->assertJsonPath('data.counts.photos', 0);
        $photo->update(['verified' => VerificationStatus::ADMIN_APPROVED]);
        $this->getJson($stats, $headers)->assertJsonPath('data.counts.photos', 1);
        $this->getJson($url)->assertJsonCount(1, 'features');
        $this->getJson($stats)->assertJsonPath('data.counts.photos', 1);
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
            'datetime' => '2019-08-03',
            'verified' => VerificationStatus::VERIFIED->value,
        ]);
        $photo->update([
            'is_public' => true,
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
            'team_approved_at' => now(),
            'team_approved_by' => $teacher->id,
        ]);

        $service = app(ClusteringService::class);
        $service->clusterGlobal(2);
        $service->clusterAllTilesForZoom(16);
        $this->assertDatabaseCount('clusters', 2);
        $this->artisan('clustering:process-dirty')->assertSuccessful();
        $this->assertDatabaseHas('clusters', ['year' => 2019, 'zoom' => 6, 'point_count' => 1]);
        $this->assertDatabaseHas('clusters', ['year' => 2019, 'zoom' => 16, 'point_count' => 1]);
        $tagPrefix = PublicMapCache::locationTagPrefix(LocationType::Country, $photo->country_id);
        $before = PublicMapCache::version();

        $this->actingAs($teacher)
            ->postJson('/api/teams/photos/revoke', ['team_id' => $team->id, 'photo_ids' => [$photo->id]])
            ->assertOk()
            ->assertJsonPath('revoked_count', 1);

        $this->assertDatabaseCount('clusters', 0);
        $this->assertNotSame($before, PublicMapCache::version());
        $this->assertNotSame($tagPrefix, PublicMapCache::locationTagPrefix(LocationType::Country, $photo->country_id));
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
        $prefix = PublicMapCache::locationTagPrefix(LocationType::Country, $photo->country_id);

        DB::transaction(function () use ($photo, $before, $prefix): void {
            $photo->update(['is_public' => false]);
            $this->assertSame($before, PublicMapCache::version());
            $this->assertSame($prefix, PublicMapCache::locationTagPrefix(LocationType::Country, $photo->country_id));
        });

        $this->assertNotSame($prefix, PublicMapCache::locationTagPrefix(LocationType::Country, $photo->country_id));
        $this->assertNotSame($before, PublicMapCache::version());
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
