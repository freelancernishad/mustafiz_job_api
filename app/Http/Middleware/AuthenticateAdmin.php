<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();

        if (!$token || tokenIsBlacklisted($token) || tokenGuardClaim($token) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $user = Auth::guard('admin')->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if (tokenIssuedBeforeRevocation($token, $user)) {
            return response()->json(['success' => false, 'message' => 'Token has been revoked. Please log in again.'], 401);
        }

        return $next($request);
    }
}
