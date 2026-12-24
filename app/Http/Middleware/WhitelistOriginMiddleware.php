<?php

namespace App\Http\Middleware;

use App\Models\AllowedOrigin;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Origin allowlist (#23).
 *
 * Fixes the fresh-deploy chicken-and-egg: the built-in frontend origins
 * from config/cors.php (plus ALLOWED_ORIGINS env) are always allowed, DB
 * rows only *add* origins. Requests without an Origin header (Stripe
 * webhook, server-to-server, curl, health check) are not browser requests
 * and pass — Origin is not an authentication boundary; auth middleware is.
 * A '*' or 'postman' row in the DB is ignored rather than honoured.
 */
class WhitelistOriginMiddleware
{
    public function handle($request, Closure $next)
    {
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        $origin = $request->header('Origin');
        if ($origin === null || $origin === '') {
            return $next($request);
        }

        if (in_array(rtrim($origin, '/'), self::allowedOrigins(), true)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'Access denied. Your origin is not allowed.',
        ], 403);
    }

    public static function allowedOrigins(): array
    {
        $origins = config('cors.allowed_origins', []);

        $envOrigins = array_filter(array_map('trim', explode(',', (string) config('app.allowed_origins', ''))));
        $origins = array_merge($origins, $envOrigins);

        try {
            if (Schema::hasTable('allowed_origins')) {
                $dbOrigins = Cache::remember('allowed_origins_list', 300, function () {
                    return AllowedOrigin::pluck('origin_url')->toArray();
                });
                $origins = array_merge($origins, $dbOrigins);
            }
        } catch (\Throwable $e) {
            // DB not ready (fresh deploy / migration) — config origins still work.
        }

        $origins = array_map(fn ($o) => rtrim(trim((string) $o), '/'), $origins);

        return array_values(array_unique(array_filter($origins, fn ($o) => $o !== '' && $o !== '*' && $o !== 'postman')));
    }
}
