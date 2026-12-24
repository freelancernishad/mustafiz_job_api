<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateUser
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();

        if (!$token || tokenIsBlacklisted($token) || tokenGuardClaim($token) !== 'user') {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $user = Auth::guard('user')->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        // OTP bypass fix (#3): an unverified account must not use protected routes.
        if (empty($user->email_verified_at)) {
            return response()->json(['success' => false, 'message' => 'Email not verified. Please verify your email first.'], 403);
        }

        if (tokenIssuedBeforeRevocation($token, $user)) {
            return response()->json(['success' => false, 'message' => 'Token has been revoked. Please log in again.'], 401);
        }

        return $next($request);
    }
}
