<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin viewing the site as a member may look but not change anything: only the account owner can.
 */
class ObserveOnlyWhileImpersonating
{
    private const ALLOWED = ['api/impersonate/stop', 'api/auth/logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! session()->has('impersonating_from') || $request->is(self::ALLOWED)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'You are viewing this account as an admin. Changes are turned off.',
            'code' => 'impersonating',
        ], 403);
    }
}
