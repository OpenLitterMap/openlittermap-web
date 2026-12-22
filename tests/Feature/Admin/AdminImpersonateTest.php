<?php

namespace Tests\Feature\Admin;

use App\Models\AdminActionLog;
use App\Models\Photo;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminImpersonateTest extends TestCase
{
    use RefreshDatabase;

    protected User $superadmin;
    protected User $admin;
    protected User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);

        $this->superadmin = User::factory()->create();
        $this->superadmin->assignRole('superadmin');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->regularUser = User::factory()->create([
            'username' => 'test-user',
        ]);
    }

    // ─── Start impersonation ─────────────────────────────

    public function test_superadmin_can_impersonate_regular_user(): void
    {
        $response = $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user_id', $this->regularUser->id)
            ->assertJsonPath('username', 'test-user');
    }

    public function test_impersonation_switches_auth_session(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->assertAuthenticatedAs($this->regularUser);
    }

    public function test_impersonation_stores_original_admin_in_session(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->withSession([])
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->assertEquals($this->superadmin->id, session('impersonating_from'));
    }

    public function test_cannot_impersonate_admin_user(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->admin->id}/impersonate")
            ->assertForbidden()
            ->assertJsonPath('message', 'Cannot impersonate admin users.');
    }

    public function test_cannot_impersonate_superadmin_user(): void
    {
        $otherSuperadmin = User::factory()->create();
        $otherSuperadmin->assignRole('superadmin');

        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$otherSuperadmin->id}/impersonate")
            ->assertForbidden()
            ->assertJsonPath('message', 'Cannot impersonate admin users.');
    }

    public function test_cannot_impersonate_yourself(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->superadmin->id}/impersonate")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot impersonate yourself.');
    }

    public function test_non_superadmin_cannot_impersonate(): void
    {
        $this->actingAsAdmin($this->admin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertForbidden()
            ->assertJsonPath('code', 'role_required');
    }

    public function test_unauthenticated_cannot_impersonate(): void
    {
        $this->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertUnauthorized();
    }

    // ─── Observer only ───────────────────────────────────

    public function test_an_impersonating_admin_can_look_but_not_change_anything(): void
    {
        $photo = Photo::factory()->create(['user_id' => $this->regularUser->id, 'is_public' => true]);

        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->getJson('/api/leaderboard')->assertOk();

        $this->postJson('/api/settings/update', ['key' => 'name', 'value' => 'Changed By Admin'])
            ->assertForbidden()
            ->assertJsonPath('code', 'impersonating');

        $this->patchJson("/api/v3/photos/{$photo->id}/visibility", ['is_public' => false])
            ->assertForbidden()
            ->assertJsonPath('code', 'impersonating');

        $this->assertSame('test-user', $this->regularUser->fresh()->username);
        $this->assertNotSame('Changed By Admin', $this->regularUser->fresh()->name);
        $this->assertTrue((bool) $photo->fresh()->is_public);

        $this->postJson('/api/impersonate/stop')->assertOk();
    }

    public function test_the_account_owner_is_not_affected(): void
    {
        $this->actingAs($this->regularUser)
            ->postJson('/api/settings/update', ['key' => 'name', 'value' => 'Changed By Owner'])
            ->assertOk();

        $this->assertSame('Changed By Owner', $this->regularUser->fresh()->name);
    }

    public function test_an_impersonating_admin_can_log_out(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->postJson('/api/auth/logout')->assertSuccessful();
    }

    // ─── Stop impersonation ──────────────────────────────

    public function test_can_stop_impersonation(): void
    {
        // Start impersonating
        $this->actingAsAdmin($this->superadmin)
            ->withSession([])
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        // Now stop — we're the regular user with impersonating_from in session
        $response = $this->postJson('/api/impersonate/stop');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user_id', $this->superadmin->id);

        $this->assertAuthenticatedAs($this->superadmin);
    }

    public function test_stop_clears_session_key(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->withSession([])
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->postJson('/api/impersonate/stop')->assertOk();

        $this->assertNull(session('impersonating_from'));
    }

    public function test_a_stop_that_errors_leaves_the_session_view_only(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        AdminActionLog::creating(fn () => throw new \RuntimeException('audit log unavailable'));

        $this->postJson('/api/impersonate/stop')->assertStatus(500);

        $this->assertSame($this->regularUser->id, auth('web')->id());
        $this->assertSame($this->superadmin->id, session('impersonating_from'));

        $this->postJson('/api/settings/update', ['key' => 'name', 'value' => 'Changed By Admin'])
            ->assertForbidden()
            ->assertJsonPath('code', 'impersonating');
    }

    public function test_an_impersonating_admin_cannot_request_the_members_data_export(): void
    {
        Queue::fake();

        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->getJson('/api/user/profile/download')
            ->assertForbidden()
            ->assertJsonPath('code', 'impersonating');

        Queue::assertNothingPushed();
    }

    public function test_a_failed_stop_signs_the_session_out(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->withSession([])
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->superadmin->removeRole('superadmin');

        $this->postJson('/api/impersonate/stop')->assertForbidden()->assertJsonPath('code', 'session_ended');

        $this->assertGuest('web');
        $this->assertNull(session('impersonating_from'));
    }

    public function test_stop_fails_when_not_impersonating(): void
    {
        $this->actingAs($this->regularUser)
            ->postJson('/api/impersonate/stop')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Not currently impersonating.');
    }
}
