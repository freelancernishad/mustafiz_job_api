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
            . '|' . $this->visitorIp($request)
        );
    }

    /**
     * Portal and dashboard call the API from their own servers, so ip() is
     * the web server for every visitor. They forward the visitor's address
     * together with a shared secret (WEB_PROXY_SECRET); without the right
     * secret the header is ignored, so nobody can fake an address.
     */
    private function visitorIp($request): string
    {
        $secret = (string) config('services.web_proxy.secret');
        $given = (string) $request->header('X-Web-Proxy-Secret');
        $ip = (string) $request->header('X-Visitor-IP');

        if ($secret !== '' && $given !== '' && hash_equals($secret, $given)
            && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }

        return (string) $request->ip();
    }
}
