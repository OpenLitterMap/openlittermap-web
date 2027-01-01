<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActionLog;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AdminTwoFactorController extends Controller
{
    private const int MAX_ATTEMPTS = 5;

    private const int DECAY_SECONDS = 60;

    /** Wrong codes allowed before the challenge is closed for the lockout period. */
    private const int LOCKOUT_FAILURES = 10;

    private const int LOCKOUT_SECONDS = 3600;

    public function __construct(private AdminTwoFactor $twoFactor)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'required' => $this->twoFactor->enforced() && $this->twoFactor->isAdmin($user),
            'enrolled' => $this->twoFactor->isEnrolled($user),
            'confirmed' => $this->twoFactor->isConfirmed($user),
        ]);
    }

    /**
     * Prove the second factor with an authenticator code.
     */
    public function challenge(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->twoFactor->isAdmin($user)) {
            return $this->twoFactor->deny('forbidden', 'Admin role required.');
        }

        if (! $this->twoFactor->isEnrolled($user)) {
            return $this->twoFactor->deny('two_factor_setup_required', 'Two-factor authentication has not been set up for this account.');
        }

        if (! $this->twoFactor->sessionSupported()) {
            return $this->twoFactor->deny('session_unsupported', 'Two-factor verification is unavailable: the session driver must not be cookie.', 500);
        }

        $request->validate(['code' => 'required|string|max:10']);

        $throttleKey = 'admin-2fa:'.$user->id;
        $lockoutKey = 'admin-2fa-failed:'.$user->id;

        if (RateLimiter::tooManyAttempts($lockoutKey, self::LOCKOUT_FAILURES)) {
            $minutes = (int) ceil(RateLimiter::availableIn($lockoutKey) / 60);

            return response()->json([
                'message' => "Too many incorrect codes. Please try again in {$minutes} minutes.",
            ], 429);
        }

        if (RateLimiter::hit($throttleKey, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            return response()->json(['message' => 'Too many attempts. Please wait a minute and try again.'], 429);
        }

        if (! $this->twoFactor->verifyCode($user, preg_replace('/\s+/', '', $request->input('code')))) {
            AdminActionLog::record('2fa.challenge_failed', $user->id, [], $user->id);

            if (RateLimiter::hit($lockoutKey, self::LOCKOUT_SECONDS) === self::LOCKOUT_FAILURES) {
                AdminActionLog::record('2fa.locked_out', $user->id, [], $user->id);
            }

            return response()->json(['message' => 'That code is not valid.'], 422);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($lockoutKey);
        $this->twoFactor->confirm($user);

        AdminActionLog::record('2fa.challenge_passed', $user->id, [], $user->id);

        return response()->json(['success' => true]);
    }
}
