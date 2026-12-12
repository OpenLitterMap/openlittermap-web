<?php

namespace Tests;

use App\Models\Users\User;
use App\Services\Achievements\Tags\TagKeyCache;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
    use RefreshDatabase;

    public const TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public const TWO_FACTOR_RECOVERY_CODE = 'recovery-code-one';

    /**
     * Set up the test environment and flush Redis.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Flush Redis before each test
        Redis::connection()->flushdb();

        // Flush cache (array driver) to reset rate limiters between tests.
        // Without this, ThrottleRequests state accumulates across tests,
        // causing intermittent 429s on LoginTest and ClusteringApiTest.
        Cache::flush();

        // Clear all tag keys from cache
        TagKeyCache::forgetAll();
    }

    /**
     * Authenticate as the given user for Sanctum-protected routes.
     *
     * When no guard is specified, uses Sanctum::actingAs so that both
     * session-based (SPA) and token-based (mobile) auth work in tests.
     */
    public function actingAs(Authenticatable $user, $guard = null): static
    {
        if ($guard === null) {
            Sanctum::actingAs($user);

            // Also set the web guard so auth:web routes (e.g. logout) work.
            parent::actingAs($user, 'web');

            return $this;
        }

        return parent::actingAs($user, $guard);
    }

    /**
     * Give the user an authenticator secret and one recovery code.
     */
    protected function enrolTwoFactor(User $user): User
    {
        $user->forceFill([
            'two_factor_secret' => self::TWO_FACTOR_SECRET,
            'two_factor_recovery_codes' => [AdminTwoFactor::hashRecoveryCode(self::TWO_FACTOR_RECOVERY_CODE)],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => 0,
        ])->save();

        return $user;
    }

    /**
     * Authenticate as an admin who is enrolled in two-factor and has just passed the challenge.
     */
    public function actingAsAdmin(User $user): static
    {
        if ($user->two_factor_confirmed_at === null) {
            $this->enrolTwoFactor($user);
        }

        $this->actingAs($user);

        app(AdminTwoFactor::class)->confirm($user, 'totp');

        return $this;
    }

    /**
     * Get or create the CLO (category_litter_object) pivot id for a category + object pair.
     */
    protected function getCloId(int $categoryId, int $objectId): int
    {
        $cloId = DB::table('category_litter_object')
            ->where('category_id', $categoryId)
            ->where('litter_object_id', $objectId)
            ->value('id');

        if ($cloId) {
            return $cloId;
        }

        return DB::table('category_litter_object')->insertGetId([
            'category_id' => $categoryId,
            'litter_object_id' => $objectId,
        ]);
    }

    /**
     * Get the CLO id for unclassified.other (for brand-only / custom-tag-only rows).
     */
    protected function getUnclassifiedOtherCloId(): int
    {
        $cloId = DB::table('category_litter_object')
            ->join('categories', 'categories.id', '=', 'category_litter_object.category_id')
            ->join('litter_objects', 'litter_objects.id', '=', 'category_litter_object.litter_object_id')
            ->where('categories.key', 'unclassified')
            ->where('litter_objects.key', 'other')
            ->value('category_litter_object.id');

        if ($cloId) {
            return $cloId;
        }

        $catId = DB::table('categories')->insertGetId(['key' => 'unclassified']);
        $objId = DB::table('litter_objects')->insertGetId(['key' => 'other']);

        return DB::table('category_litter_object')->insertGetId([
            'category_id' => $catId,
            'litter_object_id' => $objId,
        ]);
    }

    /**
     * Tear down the test environment and flush Redis.
     */
    protected function tearDown(): void
    {
        if ($this->app) {
            $this->assertSafeTestConfiguration($this->app);
            Redis::connection()->flushdb();
        }

        parent::tearDown();
    }
}
