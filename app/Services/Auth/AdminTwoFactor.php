<?php

namespace App\Services\Auth;

use App\Models\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * The single rule for whether an admin has proven their second factor.
 *
 * Every handler that returns admin data or changes an admin account must go through this class.
 */
class AdminTwoFactor
{
    public const SESSION_KEY = 'admin_2fa';

    private const ADMIN_ROLES = ['admin', 'superadmin'];

    public function __construct(private Google2FA $google2fa)
    {
    }

    public function enforced(): bool
    {
        return (bool) config('auth.admin_two_factor.enforced');
    }

    public function isAdmin(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ADMIN_ROLES);
    }

    public function isEnrolled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null;
    }

    /**
     * A proof must live on the server. The cookie driver would hand it to the browser.
     */
    public function sessionSupported(): bool
    {
        return config('session.driver') !== 'cookie';
    }

    /**
     * Changes whenever the factor is replaced or the password changes, which invalidates every earlier proof.
     */
    private function fingerprint(User $user): string
    {
        return hash('sha256', $user->getRawOriginal('two_factor_secret').'|'.$user->getAuthPassword());
    }

    /**
     * Store proof for this user in a freshly rotated session.
     */
    public function confirm(User $user, string $method): void
    {
        session()->regenerate(true);

        session()->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'factor' => $this->fingerprint($user),
            'method' => $method,
            'confirmed_at' => now()->timestamp,
        ]);
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    public function isConfirmed(User $user): bool
    {
        return $this->proofAgeInSeconds($user) !== null;
    }

    /**
     * True when this user may see admin data: enforcement is off, or they hold a valid proof.
     */
    public function passes(User $user): bool
    {
        return ! $this->enforced() || $this->isConfirmed($user);
    }

    public function deny(string $code, string $message, int $status = 403): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }

    /**
     * A recovery code never counts as fresh.
     */
    private function isFresh(User $user): bool
    {
        $age = $this->proofAgeInSeconds($user);

        return $age !== null
            && session(self::SESSION_KEY.'.method') === 'totp'
            && $age <= config('auth.admin_two_factor.fresh_minutes') * 60;
    }

    /**
     * Abort unless an admin-role account holds a fresh proof. Other accounts pass through.
     */
    public function ensureFresh(User $user): void
    {
        if (! $this->enforced() || ! $this->isAdmin($user) || $this->isFresh($user)) {
            return;
        }

        if (! $this->isEnrolled($user)) {
            abort($this->deny('two_factor_setup_required', 'Two-factor authentication has not been set up for this account.'));
        }

        abort($this->deny('two_factor_fresh_required', 'Please confirm your authenticator code to continue.'));
    }

    /**
     * Security-sensitive account changes are never allowed from an impersonated session.
     */
    public function ensureAccountChangeAllowed(User $user): void
    {
        if (session()->has('impersonating_from')) {
            abort($this->deny('impersonating', 'This change is not available while impersonating.'));
        }

        $this->ensureFresh($user);
    }

    /**
     * Verify a TOTP code and burn its time step so it cannot be used twice.
     */
    public function verifyCode(User $user, string $code): bool
    {
        $step = $this->google2fa->verifyKeyNewer(
            $user->two_factor_secret,
            $code,
            $user->two_factor_last_used_step ?? 0,
            1
        );

        if (! is_int($step)) {
            return false;
        }

        return User::withoutGlobalScopes()
            ->whereKey($user->id)
            ->where('two_factor_secret', $user->getRawOriginal('two_factor_secret'))
            ->where(function ($query) use ($step) {
                $query->whereNull('two_factor_last_used_step')
                    ->orWhere('two_factor_last_used_step', '<', $step);
            })
            ->update(['two_factor_last_used_step' => $step]) === 1;
    }

    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $hash = self::hashRecoveryCode($code);

        return DB::transaction(function () use ($user, $hash) {
            $locked = User::withoutGlobalScopes()->whereKey($user->id)->lockForUpdate()->first();
            $codes = $locked->two_factor_recovery_codes ?? [];

            if (! in_array($hash, $codes, true)) {
                return false;
            }

            $locked->forceFill([
                'two_factor_recovery_codes' => array_values(array_diff($codes, [$hash])),
            ])->save();

            return true;
        });
    }

    /**
     * @return array<int, string>
     */
    public static function generateRecoveryCodes(): array
    {
        return array_map(fn () => Str::lower(Str::random(10).'-'.Str::random(10)), range(1, 8));
    }

    public static function hashRecoveryCode(string $code): string
    {
        return hash('sha256', Str::lower(trim($code)));
    }

    /**
     * Seconds since the factor was proven, or null when there is no valid proof for this user.
     */
    private function proofAgeInSeconds(User $user): ?int
    {
        $proof = session(self::SESSION_KEY);

        if (! is_array($proof)
            || ! $this->sessionSupported()
            || ! $this->isEnrolled($user)
            || Auth::guard('web')->id() !== $user->id
            || ($proof['user_id'] ?? null) !== $user->id
            || ! hash_equals($this->fingerprint($user), (string) ($proof['factor'] ?? ''))) {
            return null;
        }

        $age = now()->timestamp - (int) ($proof['confirmed_at'] ?? 0);

        return $age >= 0 && $age <= config('auth.admin_two_factor.ttl_minutes') * 60 ? $age : null;
    }
}
