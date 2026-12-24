<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;

/**
 * Rate limiting keyed per route (deep audit D-API-3).
 *
 * Laravel's default signature is only domain+IP, so every `throttle:x,1`
 * route shared ONE counter per IP: a few OTP checks exhausted the resend
 * limit, login attempts blocked registration, coupon checks blocked
 * checkout, etc. Including the route URI gives each endpoint its own
 * bucket while keeping the configured limits unchanged.
 */
class ThrottleRequests extends BaseThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        if ($user = $request->user()) {
            $route = $request->route();
            return sha1(
                $user->getAuthIdentifier() . '|' . ($route ? $route->uri() : $request->path())
            );
        }

        $route = $request->route();

        return sha1(
            ($route ? $route->getDomain() . '|' . $route->uri() : $request->path())
            . '|' . $request->ip()
        );
    }
}
