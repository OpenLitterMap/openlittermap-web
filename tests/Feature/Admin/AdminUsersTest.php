<?php

namespace Tests\Feature\Admin;

use App\Enums\VerificationStatus;
use App\Mail\SchoolManagerInvite;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $userA;
    protected User $userB;
    protected User $userC;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->userA = User::factory()->create([
            'name' => 'Alice Smith',
            'username' => 'alice-smith',
            'email' => 'alice@example.com',
            'xp' => 500,
            'verification_required' => true,
            'created_at' => '2025-01-01',
        ]);

        $this->userB = User::factory()->create([
            'name' => 'Bob Jones',
            'username' => 'bob-jones',
            'email' => 'bob@example.com',
            'xp' => 1200,
            'verification_required' => false,
            'created_at' => '2025-06-01',
        ]);

        $this->userC = User::factory()->create([
            'name' => 'Charlie Brown',
            'username' => 'charlie-brown',
            'email' => 'charlie@example.com',
            'xp' => 100,
            'verification_required' => true,
            'created_at' => '2025-03-01',
        ]);
    }

    // ─── List users ──────────────────────────────────────

    public function test_admin_can_list_users(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(4, 'users.data'); // admin + 3 users
    }

    public function test_response_includes_expected_fields(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users');

        $response->assertOk();

        $userData = collect($response->json('users.data'))
            ->firstWhere('id', $this->userA->id);

        $this->assertEquals('Alice Smith', $userData['name']);
        $this->assertEquals('alice-smith', $userData['username']);
        $this->assertEquals('alice@example.com', $userData['email']);
        $this->assertEquals(500, $userData['xp']);
        $this->assertTrue($userData['verification_required']);
        $this->assertFalse($userData['is_trusted']);
        $this->assertArrayHasKey('photos_count', $userData);
        $this->assertArrayHasKey('pending_photos', $userData);
        $this->assertArrayHasKey('roles', $userData);
    }

    public function test_includes_photos_count(): void
    {
        Photo::factory()->count(3)->create(['user_id' => $this->userA->id]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users');

        $userData = collect($response->json('users.data'))
            ->firstWhere('id', $this->userA->id);

        $this->assertEquals(3, $userData['photos_count']);
    }

    public function test_includes_pending_photos_count(): void
    {
        // 2 pending public photos, one at each status below admin approval
        foreach ([VerificationStatus::UNVERIFIED, VerificationStatus::VERIFIED] as $status) {
            Photo::factory()->awaitingAdminReview()->create([
                'user_id' => $this->userA->id,
                'verified' => $status->value,
            ]);
        }

        // 1 untagged photo — nothing to approve, so not pending
        Photo::factory()->create([
            'user_id' => $this->userA->id,
            'is_public' => true,
            'verified' => VerificationStatus::UNVERIFIED->value,
            'summary' => null,
        ]);

        // 1 approved photo — should NOT count as pending
        Photo::factory()->create([
            'user_id' => $this->userA->id,
            'is_public' => true,
            'verified' => VerificationStatus::ADMIN_APPROVED->value,
        ]);

        // 1 private photo — should NOT count as pending
        Photo::factory()->create([
            'user_id' => $this->userA->id,
            'is_public' => false,
            'verified' => VerificationStatus::VERIFIED->value,
        ]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users');

        $userData = collect($response->json('users.data'))
            ->firstWhere('id', $this->userA->id);

        $this->assertEquals(2, $userData['pending_photos']);
    }

    // ─── Search ──────────────────────────────────────────

    public function test_search_by_name(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?search=Alice');

        $response->assertOk()
            ->assertJsonCount(1, 'users.data')
            ->assertJsonPath('users.data.0.name', 'Alice Smith');
    }

    public function test_search_by_username(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?search=bob-jones');

        $response->assertOk()
            ->assertJsonCount(1, 'users.data')
            ->assertJsonPath('users.data.0.username', 'bob-jones');
    }

    public function test_search_by_email(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?search=charlie@example');

        $response->assertOk()
            ->assertJsonCount(1, 'users.data');
    }

    // ─── Trust filter ────────────────────────────────────

    public function test_filter_trusted_users(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?trust_filter=trusted');

        $response->assertOk();

        $users = $response->json('users.data');
        foreach ($users as $user) {
            $this->assertTrue($user['is_trusted']);
        }
    }

    public function test_filter_untrusted_users(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?trust_filter=untrusted');

        $response->assertOk();

        $users = $response->json('users.data');
        foreach ($users as $user) {
            $this->assertFalse($user['is_trusted']);
        }
    }

    // ─── Sorting ─────────────────────────────────────────

    public function test_sort_by_xp_desc(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?sort_by=xp&sort_dir=desc');

        $response->assertOk();

        $xpValues = array_column($response->json('users.data'), 'xp');
        $this->assertEquals($xpValues, collect($xpValues)->sortDesc()->values()->all());
    }

    public function test_sort_by_photos_count(): void
    {
        Photo::factory()->count(5)->create(['user_id' => $this->userC->id]);
        Photo::factory()->count(2)->create(['user_id' => $this->userA->id]);

        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?sort_by=photos_count&sort_dir=desc');

        $response->assertOk();

        $counts = array_column($response->json('users.data'), 'photos_count');
        $this->assertEquals($counts, collect($counts)->sortDesc()->values()->all());
    }

    public function test_sort_by_created_at_asc(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?sort_by=created_at&sort_dir=asc');

        $response->assertOk();

        $dates = array_column($response->json('users.data'), 'created_at');
        $this->assertEquals($dates, collect($dates)->sort()->values()->all());
    }

    // ─── Pagination ──────────────────────────────────────

    public function test_pagination_works(): void
    {
        $response = $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?per_page=2&page=1');

        $response->assertOk()
            ->assertJsonCount(2, 'users.data')
            ->assertJsonPath('users.total', 4);
    }

    // ─── Auth ────────────────────────────────────────────

    public function test_non_admin_is_forbidden(): void
    {
        $this->actingAs($this->userA)
            ->getJson('/api/admin/users')
            ->assertForbidden();
    }

    public function test_guest_is_unauthorized(): void
    {
        $this->getJson('/api/admin/users')
            ->assertUnauthorized();
    }

    // ─── School manager role ─────────────────────────────

    public function test_superadmin_can_grant_school_manager_role(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole('superadmin');

        $this->assertFalse($this->userA->hasRole('school_manager'));

        $response = $this->actingAsAdmin($superadmin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => true,
            ]);

        $response->assertOk()
            ->assertJsonPath('school_manager', true);

        $this->assertTrue($this->userA->fresh()->hasRole('school_manager'));
    }

    public function test_granting_school_manager_sets_remaining_teams(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole('superadmin');

        $this->userA->update(['remaining_teams' => 0]);

        $this->actingAsAdmin($superadmin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => true,
            ])
            ->assertOk();

        $this->assertEquals(1, $this->userA->fresh()->remaining_teams);
    }

    public function test_superadmin_can_revoke_school_manager_role(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole('superadmin');

        Role::firstOrCreate(['name' => 'school_manager', 'guard_name' => 'web']);
        $this->userA->assignRole('school_manager');

        $response = $this->actingAsAdmin($superadmin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => false,
            ]);

        $response->assertOk()
            ->assertJsonPath('school_manager', false);

        $this->assertFalse($this->userA->fresh()->hasRole('school_manager'));
    }

    public function test_non_superadmin_cannot_toggle_school_manager(): void
    {
        $this->actingAsAdmin($this->admin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => true,
            ])
            ->assertForbidden();
    }

    public function test_granting_school_manager_sends_invite_email(): void
    {
        Mail::fake();

        $superadmin = User::factory()->create();
        $superadmin->assignRole('superadmin');

        $this->actingAsAdmin($superadmin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => true,
            ])
            ->assertOk();

        Mail::assertQueued(SchoolManagerInvite::class, function ($mail) {
            return $mail->hasTo($this->userA->email)
                && $mail->user->id === $this->userA->id;
        });
    }

    public function test_revoking_school_manager_does_not_send_email(): void
    {
        Mail::fake();

        $superadmin = User::factory()->create();
        $superadmin->assignRole('superadmin');

        Role::firstOrCreate(['name' => 'school_manager', 'guard_name' => 'web']);
        $this->userA->assignRole('school_manager');

        $this->actingAsAdmin($superadmin)
            ->postJson("/api/admin/users/{$this->userA->id}/school-manager", [
                'enabled' => false,
            ])
            ->assertOk();

        Mail::assertNothingQueued();
    }

    // ─── Filters ─────────────────────────────────────────

    /**
     * @return array<int, int>
     */
    private function listedIds(string $query): array
    {
        return $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?'.$query)
            ->assertOk()
            ->json('users.data.*.id');
    }

    private function pendingPhotoFor(User $user): Photo
    {
        return Photo::factory()->awaitingAdminReview()->create(['user_id' => $user->id]);
    }

    public function test_flagged_false_does_not_filter(): void
    {
        $this->userA->update(['username_flagged' => true]);

        $this->assertCount(4, $this->listedIds('flagged=false'));
        $this->assertSame([$this->userA->id], $this->listedIds('flagged=true'));
    }

    public function test_filter_by_role(): void
    {
        $this->assertSame([$this->admin->id], $this->listedIds('role=admin'));
        $this->assertEqualsCanonicalizing(
            [$this->userA->id, $this->userB->id, $this->userC->id],
            $this->listedIds('role=none')
        );
        $this->assertSame([], $this->listedIds('role=helper'));
    }

    public function test_filter_by_account_verified(): void
    {
        User::query()->update(['verified' => true]);
        $this->userC->update(['verified' => false]);

        $this->assertSame([$this->userC->id], $this->listedIds('verified=false'));
        $this->assertNotContains($this->userC->id, $this->listedIds('verified=true'));
    }

    public function test_filter_by_has_photos_ignores_deleted_photos(): void
    {
        Photo::factory()->create(['user_id' => $this->userA->id]);
        Photo::factory()->create(['user_id' => $this->userB->id])->delete();

        $this->assertSame([$this->userA->id], $this->listedIds('has_photos=true'));
        $this->assertContains($this->userB->id, $this->listedIds('has_photos=false'));
        $this->assertNotContains($this->userA->id, $this->listedIds('has_photos=false'));
    }

    public function test_filter_and_sort_by_pending(): void
    {
        $this->pendingPhotoFor($this->userA);
        $this->pendingPhotoFor($this->userC);
        $this->pendingPhotoFor($this->userC);

        $this->assertEqualsCanonicalizing([$this->userA->id, $this->userC->id], $this->listedIds('has_pending=true'));
        $this->assertSame(
            [$this->userC->id, $this->userA->id],
            array_slice($this->listedIds('sort_by=pending_photos_count&sort_dir=desc'), 0, 2)
        );
    }

    public function test_pending_count_follows_the_queue_exclusions(): void
    {
        $this->pendingPhotoFor($this->userA);
        $this->userA->update(['prevent_others_tagging_my_photos' => true]);

        $this->assertSame([], $this->listedIds('has_pending=true'));

        $listed = $this->actingAsAdmin($this->admin)->getJson('/api/admin/users?per_page=100')->json('users.data');
        $this->assertSame(0, collect($listed)->firstWhere('id', $this->userA->id)['pending_photos']);
    }

    public function test_filter_by_joined_period_counts_back_from_now(): void
    {
        $this->userA->forceFill(['created_at' => now()->subHours(23)])->save();
        $this->userB->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->userC->forceFill(['created_at' => now()->subDays(29)])->save();
        $this->admin->forceFill(['created_at' => now()->subDays(400)])->save();

        $this->assertSame([$this->userA->id], $this->listedIds('joined=24h'));
        $this->assertSame([$this->userA->id, $this->userB->id], $this->listedIds('joined=7d'));
        $this->assertCount(3, $this->listedIds('joined=30d'));
        $this->assertCount(3, $this->listedIds('joined=1y'));

        $this->actingAsAdmin($this->admin)->getJson('/api/admin/users?joined=2w')->assertStatus(422);
    }

    public function test_filter_by_joined_range_is_inclusive(): void
    {
        $this->assertSame([$this->userC->id], $this->listedIds('joined_from=2025-02-01&joined_to=2025-03-01'));
    }

    public function test_search_treats_wildcards_literally(): void
    {
        $this->assertSame([], $this->listedIds('search=_'));
        $this->assertSame([], $this->listedIds('search=%25'));
    }

    public function test_pages_do_not_overlap_when_the_sort_column_ties(): void
    {
        User::query()->update(['xp' => 0]);

        $first = $this->listedIds('sort_by=xp&per_page=2&page=1');
        $second = $this->listedIds('sort_by=xp&per_page=2&page=2');

        $this->assertCount(4, array_unique([...$first, ...$second]));

        $ids = User::query()->orderBy('id')->pluck('id')->all();
        $this->assertSame($ids, $this->listedIds('sort_by=xp&sort_dir=asc'));
        $this->assertSame(array_reverse($ids), $this->listedIds('sort_by=xp&sort_dir=desc'));
    }

    public function test_empty_and_zero_query_values_do_not_widen_or_break_the_list(): void
    {
        $this->userA->update(['name' => 'Zed', 'username' => 'zed', 'email' => 'zed@example.com']);

        $everyone = User::query()->count();
        $containingZero = User::query()->get()
            ->filter(fn (User $user) => str_contains($user->name.$user->username.$user->email, '0'))
            ->pluck('id')->all();

        $this->assertEqualsCanonicalizing($containingZero, $this->listedIds('search=0&per_page=100'));
        $this->assertNotContains($this->userA->id, $containingZero);
        $this->assertCount($everyone, $this->listedIds('trust_filter=&sort_dir=&sort_by=&search='));
    }

    public function test_an_inverted_joined_range_is_rejected(): void
    {
        $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?joined_from=2025-03-01&joined_to=2025-02-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('joined_to');
    }

    public function test_unknown_filter_values_are_rejected(): void
    {
        $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users?role=owner')
            ->assertStatus(422);
    }
}
