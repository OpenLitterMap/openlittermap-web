<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\IsAdmin;
use App\Models\AdminActionLog;
use App\Models\Users\User;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    protected User $admin;

    protected User $superadmin;

    protected User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);

        $this->admin = User::factory()->create(['password' => 'secret-password']);
        $this->admin->assignRole('admin');

        $this->superadmin = User::factory()->create(['password' => 'secret-password']);
        $this->superadmin->assignRole('superadmin');

        $this->regularUser = User::factory()->create(['password' => 'secret-password']);
    }

    private function currentCode(): string
    {
        return app(Google2FA::class)->getCurrentOtp(self::TWO_FACTOR_SECRET);
    }

    /**
     * A six-digit code that is not valid in the current, previous or next time step.
     */
    private function wrongCode(): string
    {
        $google2fa = app(Google2FA::class);
        $step = (int) floor(time() / 30);
        $valid = array_map(fn ($offset) => $google2fa->oathTotp(self::TWO_FACTOR_SECRET, $step + $offset), [-2, -1, 0, 1, 2]);

        return collect(['000000', '111111', '222222', '333333', '444444', '555555'])->diff($valid)->first();
    }

    // ─── Proof rule ──────────────────────────────────────

    public function test_admin_pages_redirect_guests_and_non_admins_home(): void
    {
        $paths = ['/admin', '/admin/', '/admin/queue?user_id=42', '/admin/users', '/admin/redis/42'];
        $helper = User::factory()->create();
        $helper->assignRole(Role::firstOrCreate(['name' => 'helper', 'guard_name' => 'web']));

        foreach ([null, $this->regularUser, $helper] as $visitor) {
            if ($visitor) {
                $this->actingAs($visitor);
            }
            foreach ($paths as $path) {
                $this->get($path)->assertRedirect('/')->assertSessionMissing('url.intended');
            }
        }
    }

    public function test_both_admin_roles_can_load_the_page_before_the_two_factor_challenge(): void
    {
        $this->withoutVite();
        foreach ([$this->admin, $this->superadmin] as $admin) {
            $this->actingAs($admin)->get('/admin')->assertOk()->assertViewIs('app');
            $this->get('/admin/queue')->assertOk()->assertViewIs('app');
        }
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->getJson('/api/admin/users')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'unauthenticated');
    }

    public function test_non_admin_is_forbidden(): void
    {
        $this->actingAs($this->regularUser)
            ->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_unenrolled_admin_must_be_set_up(): void
    {
        $this->actingAs($this->admin)
            ->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_setup_required');
    }

    public function test_enrolled_admin_without_proof_is_challenged(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_admin_with_proof_gets_data(): void
    {
        $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/users')
            ->assertOk();
    }

    public function test_expired_proof_is_rejected(): void
    {
        $this->actingAsAdmin($this->admin);

        $this->travel(config('auth.admin_two_factor.ttl_minutes') + 1)->minutes();

        $this->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_proof_for_another_user_is_rejected(): void
    {
        $this->actingAsAdmin($this->admin);

        $this->actingAs($this->enrolTwoFactor($this->superadmin))
            ->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_proof_dies_when_the_password_changes(): void
    {
        $this->actingAsAdmin($this->admin);

        $this->admin->forceFill(['password' => 'a-new-password'])->save();

        $this->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_proof_dies_when_the_factor_is_replaced(): void
    {
        $this->actingAsAdmin($this->admin);

        $this->admin->forceFill(['two_factor_secret' => 'KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU'])->save();

        $this->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_cookie_session_driver_is_rejected(): void
    {
        $this->actingAsAdmin($this->admin);

        config(['session.driver' => 'cookie']);

        $this->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_enforcement_off_allows_admin_without_proof(): void
    {
        config(['auth.admin_two_factor.enforced' => false]);

        $this->actingAs($this->admin)
            ->getJson('/api/admin/users')
            ->assertOk();
    }

    public function test_missing_runtime_configuration_still_requires_proof(): void
    {
        config(['auth.admin_two_factor' => []]);

        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->getJson('/api/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_production_requires_proof_even_with_a_cached_false_setting(): void
    {
        $environment = $this->app['env'];
        $this->app['env'] = 'production';
        config(['auth.admin_two_factor.enforced' => false]);

        try {
            $this->actingAs($this->enrolTwoFactor($this->admin))
                ->getJson('/api/admin/two-factor/status')->assertJsonPath('required', true);
            $this->getJson('/api/admin/users')
                ->assertForbidden()
                ->assertJsonPath('code', 'two_factor_required');
            $this->actingAs($this->enrolTwoFactor($this->superadmin))->get('/horizon')->assertForbidden();
        } finally {
            $this->app['env'] = $environment;
        }
    }

    // ─── Bearer tokens ───────────────────────────────────

    public function test_bearer_token_cannot_reach_admin_routes(): void
    {
        $token = $this->enrolTwoFactor($this->admin)->createToken('mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/users')->assertUnauthorized();

        $this->withToken($token)
            ->getJson('/api/redis-data')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_bearer_token_cannot_call_the_challenge(): void
    {
        $token = $this->enrolTwoFactor($this->admin)->createToken('mobile')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertUnauthorized();
    }

    // ─── Challenge ───────────────────────────────────────

    public function test_valid_code_grants_proof(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->withSession(['marker' => true]);

        $sessionId = session()->getId();

        $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotSame($sessionId, session()->getId());

        $this->getJson('/api/admin/users')->assertOk();

        $this->assertDatabaseHas('admin_action_logs', [
            'action' => '2fa.challenge_passed',
            'admin_id' => $this->admin->id,
        ]);
    }

    public function test_wrong_code_is_rejected(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->postJson('/api/admin/two-factor/challenge', ['code' => $this->wrongCode()])
            ->assertStatus(422);

        $this->getJson('/api/admin/users')->assertForbidden();

        $this->assertDatabaseHas('admin_action_logs', ['action' => '2fa.challenge_failed']);
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $code = $this->currentCode();

        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->postJson('/api/admin/two-factor/challenge', ['code' => $code])
            ->assertOk();

        $this->postJson('/api/admin/two-factor/challenge', ['code' => $code])
            ->assertStatus(422);
    }

    public function test_challenge_is_rate_limited(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin));

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->wrongCode()])->assertStatus(422);
        }

        $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertStatus(429);
    }

    public function test_repeated_wrong_codes_lock_the_challenge_for_an_hour(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin));

        foreach (range(1, 2) as $minute) {
            foreach (range(1, 5) as $attempt) {
                $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->wrongCode()])->assertStatus(422);
            }

            $this->travel(61)->seconds();
        }

        $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many incorrect codes. Please try again in 58 minutes.');

        $this->assertSame(1, AdminActionLog::where('action', '2fa.locked_out')->count());

        $this->travel(1)->hours();

        $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])->assertOk();
    }

    public function test_a_correct_code_clears_the_count_of_wrong_codes(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin));

        foreach (range(1, 2) as $round) {
            foreach (range(1, 4) as $attempt) {
                $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->wrongCode()])->assertStatus(422);
            }

            User::whereKey($this->admin->id)->update(['two_factor_last_used_step' => 0]);
            $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])->assertOk();
        }

        foreach (range(1, 4) as $attempt) {
            $this->postJson('/api/admin/two-factor/challenge', ['code' => $this->wrongCode()])->assertStatus(422);
        }

        $this->assertDatabaseMissing('admin_action_logs', ['action' => '2fa.locked_out']);
    }

    public function test_non_admin_cannot_use_the_challenge(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->regularUser))
            ->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');

        $this->assertDatabaseCount('admin_action_logs', 0);
    }

    public function test_unenrolled_admin_cannot_use_the_challenge(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/admin/two-factor/challenge', ['code' => '123456'])
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_setup_required');
    }

    public function test_status_reports_state(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->getJson('/api/admin/two-factor/status')
            ->assertOk()
            ->assertJson(['required' => true, 'enrolled' => true, 'confirmed' => false]);

        $this->actingAsAdmin($this->admin)
            ->getJson('/api/admin/two-factor/status')
            ->assertJson(['confirmed' => true]);
    }

    public function test_trust_change_is_audited(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/trust", ['trusted' => true])
            ->assertOk();

        $this->assertDatabaseHas('admin_action_logs', [
            'action' => 'user.trust_changed',
            'admin_id' => $this->superadmin->id,
            'target_user_id' => $this->regularUser->id,
        ]);
    }

    // ─── Sensitive account changes ───────────────────────

    public function test_admin_email_change_needs_the_authenticator_code(): void
    {
        $original = $this->enrolTwoFactor($this->admin)->email;

        $this->actingAs($this->admin)
            ->postJson('/api/settings/update', ['key' => 'email', 'value' => 'new@example.com'])
            ->assertJsonPath('code', 'two_factor_required');

        $this->postJson('/api/settings/details', [
            'name' => 'Changed Name',
            'username' => $this->admin->username,
            'email' => 'new@example.com',
        ])->assertJsonPath('code', 'two_factor_required');

        $this->admin->refresh();
        $this->assertSame($original, $this->admin->email);
        $this->assertNotSame('Changed Name', $this->admin->name);

        $this->actingAsAdmin($this->admin)
            ->postJson('/api/settings/update', ['key' => 'email', 'value' => 'new@example.com'])
            ->assertOk();

        $this->assertSame('new@example.com', $this->admin->fresh()->email);
    }

    public function test_admin_password_change_and_deletion_need_the_authenticator_code(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->patchJson('/api/settings/details/password', [
                'oldpassword' => 'secret-password',
                'password' => 'another-password',
                'password_confirmation' => 'another-password',
            ])->assertJsonPath('code', 'two_factor_required');

        $this->postJson('/api/settings/delete-account', ['password' => 'secret-password'])
            ->assertJsonPath('code', 'two_factor_required');

        $this->assertDatabaseHas('users', ['id' => $this->admin->id]);
        $this->assertTrue(Hash::check('secret-password', $this->admin->fresh()->password));
    }

    public function test_admin_token_cannot_change_email(): void
    {
        $token = $this->enrolTwoFactor($this->admin)->createToken('mobile')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/settings/update', ['key' => 'email', 'value' => 'new@example.com'])
            ->assertJsonPath('code', 'two_factor_required');
    }

    public function test_regular_users_are_unaffected(): void
    {
        $this->actingAs($this->regularUser)
            ->postJson('/api/settings/update', ['key' => 'email', 'value' => 'regular-new@example.com'])
            ->assertOk();

        $this->assertSame('regular-new@example.com', $this->regularUser->fresh()->email);
    }

    // ─── Impersonation ───────────────────────────────────

    public function test_impersonation_discards_proof_and_blocks_account_changes(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->assertNull(session(AdminTwoFactor::SESSION_KEY));

        $this->actingAs($this->regularUser)
            ->postJson('/api/settings/update', ['key' => 'email', 'value' => 'hijack@example.com'])
            ->assertForbidden()
            ->assertJsonPath('code', 'impersonating');

        $this->postJson('/api/settings/delete-account', ['password' => 'secret-password'])
            ->assertJsonPath('code', 'impersonating');

        $this->postJson('/api/impersonate/stop')->assertOk();

        $this->actingAs($this->superadmin)
            ->getJson('/api/admin/users')
            ->assertJsonPath('code', 'two_factor_required');

        $this->assertDatabaseHas('admin_action_logs', [
            'action' => 'impersonate.start',
            'admin_id' => $this->superadmin->id,
            'target_user_id' => $this->regularUser->id,
        ]);
        $this->assertDatabaseHas('admin_action_logs', ['action' => 'impersonate.stop']);
    }

    public function test_stop_refuses_when_original_account_lost_superadmin(): void
    {
        $this->actingAsAdmin($this->superadmin)
            ->postJson("/api/admin/users/{$this->regularUser->id}/impersonate")
            ->assertOk();

        $this->superadmin->removeRole('superadmin');

        $this->actingAs($this->regularUser)
            ->postJson('/api/impersonate/stop')
            ->assertForbidden();
    }

    // ─── Lifecycle ───────────────────────────────────────

    public function test_web_logout_clears_the_proof(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin($this->admin);

        $this->get('/logout')->assertRedirect('/')->assertSessionHas('logged_out', true);

        $this->assertNull(session(AdminTwoFactor::SESSION_KEY));
        $this->get('/')->assertOk()->assertSee('data-logged-out');
        $this->get('/')->assertOk()->assertDontSee('data-logged-out');
    }

    public function test_password_reset_revokes_admin_tokens(): void
    {
        $this->enrolTwoFactor($this->admin)->createToken('mobile');
        $token = app('auth.password.broker')->createToken($this->admin);

        $this->postJson('/api/password/reset', [
            'token' => $token,
            'email' => $this->admin->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertOk()
            ->assertJsonMissingPath('user.two_factor_secret');

        $this->assertSame(0, $this->admin->tokens()->count());
        $this->assertNotNull($this->admin->fresh()->two_factor_confirmed_at);
    }

    // ─── Dashboards ──────────────────────────────────────

    public function test_dashboard_gates_need_proof(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->superadmin));

        $this->assertFalse(Gate::forUser($this->superadmin)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($this->superadmin)->allows('viewPulse'));

        $this->actingAsAdmin($this->superadmin);

        $this->assertTrue(Gate::forUser($this->superadmin)->allows('viewHorizon'));
        $this->assertTrue(Gate::forUser($this->superadmin)->allows('viewPulse'));
        $this->assertFalse(Gate::forUser($this->admin)->allows('viewHorizon'));
    }

    public function test_a_matching_permission_does_not_replace_proof(): void
    {
        foreach (['viewHorizon', 'viewPulse'] as $ability) {
            $this->superadmin->givePermissionTo(Permission::firstOrCreate(['name' => $ability, 'guard_name' => 'web']));
        }

        $this->actingAs($this->enrolTwoFactor($this->superadmin));

        $this->get('/horizon')->assertForbidden();
        $this->get('/pulse')->assertForbidden();

        $this->actingAsAdmin($this->superadmin);

        $this->get('/horizon')->assertOk()->assertSee('/js/session-sync.js');
        $this->get('/pulse')->assertOk()->assertSee('/js/session-sync.js');
    }

    public function test_dashboards_stay_superadmin_only_whatever_permissions_say(): void
    {
        foreach (['viewHorizon', 'viewPulse'] as $ability) {
            $this->admin->givePermissionTo(Permission::firstOrCreate(['name' => $ability, 'guard_name' => 'web']));
        }

        $this->actingAsAdmin($this->admin);

        $this->get('/horizon')->assertForbidden();
        $this->get('/pulse')->assertForbidden();
    }

    public function test_pulse_reapplies_the_admin_check_on_dashboard_updates(): void
    {
        $this->assertContains(
            IsAdmin::class,
            app(\Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware::class)->getPersistentMiddleware()
        );
    }

    public function test_challenge_is_refused_on_the_cookie_session_driver(): void
    {
        config(['session.driver' => 'cookie']);

        $this->actingAs($this->enrolTwoFactor($this->admin))
            ->postJson('/api/admin/two-factor/challenge', ['code' => $this->currentCode()])
            ->assertStatus(500)
            ->assertJsonPath('code', 'session_unsupported');

        $this->assertSame(0, $this->admin->fresh()->two_factor_last_used_step);
    }

    public function test_unenrolled_admin_is_told_to_set_up_before_a_sensitive_change(): void
    {
        $this->actingAs($this->admin)
            ->patchJson('/api/settings/details/password', ['oldpassword' => 'secret-password', 'password' => 'New-password-123', 'password_confirmation' => 'New-password-123'])
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_setup_required');
    }

    public function test_spa_login_returns_role_names(): void
    {
        $this->admin->forceFill(['password' => 'secret-password'])->save();

        $this->postJson('/api/auth/login', ['identifier' => $this->admin->email, 'password' => 'secret-password'])
            ->assertOk()
            ->assertJsonPath('user.roles.0.name', 'admin');
    }

    public function test_horizon_requires_proof_over_http(): void
    {
        $this->actingAs($this->enrolTwoFactor($this->superadmin))->get('/horizon')->assertForbidden();

        $this->actingAsAdmin($this->superadmin)->get('/horizon')->assertOk();
    }

    public function test_local_horizon_still_requires_superadmin_with_enforcement_off(): void
    {
        $environment = $this->app['env'];
        $this->app['env'] = 'local';
        config(['auth.admin_two_factor.enforced' => false]);

        try {
            foreach ([null, $this->regularUser, $this->admin] as $user) {
                if ($user) {
                    $this->actingAs($user);
                }
                $this->get('/horizon')->assertForbidden();
                $this->getJson('/horizon/api/stats')->assertForbidden();
            }

            $this->actingAs($this->superadmin)->get('/horizon')->assertOk();
            $this->getJson('/horizon/api/stats')->assertOk()->assertDontSee('/js/session-sync.js');
        } finally {
            $this->app['env'] = $environment;
        }
    }

    // ─── Console enrolment ───────────────────────────────

    public function test_console_enrols_an_admin(): void
    {
        $this->partialMock(Google2FA::class, function ($mock) {
            $mock->shouldReceive('generateSecretKey')->andReturn(self::TWO_FACTOR_SECRET);
        });

        $this->artisan('olm:2fa:enroll', ['email' => $this->admin->email])
            ->expectsQuestion('Current 6-digit code', $this->currentCode())
            ->assertSuccessful();

        $this->admin->refresh();

        $this->assertNotNull($this->admin->two_factor_confirmed_at);
        $this->assertSame(self::TWO_FACTOR_SECRET, $this->admin->two_factor_secret);
        $this->assertNotSame(self::TWO_FACTOR_SECRET, $this->admin->getRawOriginal('two_factor_secret'));

        $this->assertDatabaseHas('admin_action_logs', [
            'action' => '2fa.enrolled',
            'admin_id' => null,
            'target_user_id' => $this->admin->id,
        ]);
    }

    public function test_console_wrong_code_changes_nothing(): void
    {
        $this->enrolTwoFactor($this->admin);
        $before = $this->admin->getRawOriginal('two_factor_secret');

        $this->partialMock(Google2FA::class, function ($mock) {
            $mock->shouldReceive('generateSecretKey')->andReturn(self::TWO_FACTOR_SECRET);
        });

        $this->artisan('olm:2fa:enroll', ['email' => $this->admin->email])
            ->expectsConfirmation('This account is already enrolled. Replace its authenticator?', 'yes')
            ->expectsQuestion('Current 6-digit code', $this->wrongCode())
            ->assertFailed();

        $this->assertSame($before, $this->admin->fresh()->getRawOriginal('two_factor_secret'));
    }

    public function test_console_keeps_the_factor_when_replacing_is_declined(): void
    {
        $this->enrolTwoFactor($this->admin);
        $before = $this->admin->getRawOriginal('two_factor_secret');

        $this->artisan('olm:2fa:enroll', ['email' => $this->admin->email])
            ->expectsConfirmation('This account is already enrolled. Replace its authenticator?', 'no')
            ->assertFailed();

        $this->assertSame($before, $this->admin->fresh()->getRawOriginal('two_factor_secret'));
        $this->assertDatabaseMissing('admin_action_logs', ['action' => '2fa.enrolled']);
    }

    public function test_console_refuses_non_admins(): void
    {
        $this->artisan('olm:2fa:enroll', ['email' => $this->regularUser->email])->assertFailed();

        $this->assertNull($this->regularUser->fresh()->two_factor_confirmed_at);
    }

    // ─── Serialisation ───────────────────────────────────

    public function test_factor_columns_are_never_serialised(): void
    {
        $json = $this->enrolTwoFactor($this->admin)->fresh()->toArray();

        $this->assertArrayNotHasKey('two_factor_secret', $json);
        $this->assertArrayNotHasKey('two_factor_confirmed_at', $json);
        $this->assertArrayNotHasKey('two_factor_last_used_step', $json);
    }
}
