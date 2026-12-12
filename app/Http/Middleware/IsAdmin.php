<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    public function __construct(private AdminTwoFactor $twoFactor)
    {
    }

    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $user = Auth::user();

        if (! $user) {
            return $this->twoFactor->deny('unauthenticated', 'Unauthenticated.', 401);
        }

        if (! $this->twoFactor->isAdmin($user)) {
            return $this->twoFactor->deny('forbidden', 'Admin role required.');
        }

        if ($role !== null && ! $user->hasRole($role)) {
            return $this->twoFactor->deny('role_required', ucfirst($role).' role required.');
        }

        if ($this->twoFactor->enforced() && ! $this->twoFactor->isEnrolled($user)) {
            return $this->twoFactor->deny('two_factor_setup_required', 'Two-factor authentication has not been set up for this account.');
        }

        if (! $this->twoFactor->passes($user)) {
            return $this->twoFactor->deny('two_factor_required', 'Please confirm your authenticator code to continue.');
        }

        return $next($request);
    }
}
