<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActionLog;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class AdminTwoFactorController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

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
     * Prove the second factor with an authenticator code or a one-time recovery code.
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

        $request->validate([
            'code' => 'required_without:recovery_code|nullable|string|max:10',
            'recovery_code' => 'required_without:code|nullable|string|max:40',
        ]);

        $throttleKey = 'admin-2fa:'.$user->id;

        if (RateLimiter::hit($throttleKey, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            return response()->json(['message' => 'Too many attempts. Please wait a minute and try again.'], 429);
        }

        $method = $request->filled('recovery_code') ? 'recovery' : 'totp';

        $valid = $method === 'recovery'
            ? $this->twoFactor->consumeRecoveryCode($user, (string) $request->input('recovery_code'))
            : $this->twoFactor->verifyCode($user, preg_replace('/\s+/', '', (string) $request->input('code')));

        if (! $valid) {
            AdminActionLog::record('2fa.challenge_failed', $user->id, ['method' => $method], $user->id);

            return response()->json(['message' => 'That code is not valid.'], 422);
        }

        RateLimiter::clear($throttleKey);
        $this->twoFactor->confirm($user, $method);

        AdminActionLog::record(
            $method === 'recovery' ? '2fa.recovery_code_used' : '2fa.challenge_passed',
            $user->id,
            [],
            $user->id
        );

        if ($method === 'recovery') {
            rescue(fn () => Mail::raw(
                'A recovery code was just used to access the OpenLitterMap admin area with your account. If this was not you, contact the site operator immediately.',
                fn ($message) => $message->to($user->email)->subject('OpenLitterMap: recovery code used')
            ));
        }

        return response()->json(['success' => true]);
    }
}
