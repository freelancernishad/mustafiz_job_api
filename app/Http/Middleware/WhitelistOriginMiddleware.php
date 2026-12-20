<?php

namespace App\Http\Middleware;

use App\Models\AllowedOrigin;
use Closure;

class WhitelistOriginMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // Let HandleCors answer preflight requests immediately without hitting the DB
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        $allowedOrigins = \Illuminate\Support\Facades\Cache::remember('allowed_origins_list', 300, function () {
            return AllowedOrigin::pluck('origin_url')->toArray();
        });

        if (in_array('*', $allowedOrigins, true)) {
            return $next($request);
        }

        // Get the 'Origin' header from the request
        $origin = $request->header('Origin');

        // If the origin is empty, check if 'postman' (empty origin) is allowed
        if ($origin === '' || $origin === null) {
            if (!in_array('postman', $allowedOrigins, true)) {
                return response()->json([
                    'message' => 'Access denied. Empty origin is not allowed.',
                ], 403);
            }
        } else {
            if (!in_array($origin, $allowedOrigins, true)) {
                return response()->json([
                    'message' => 'Access denied. Your origin is not allowed.',
                ], 403);
            }
        }

        return $next($request);
    }
}
