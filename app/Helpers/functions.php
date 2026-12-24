<?php

use Carbon\Carbon;
use App\Models\TokenBlacklist;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Blacklist a JWT by storing only its SHA-256 hash (#14) — a DB leak no
 * longer hands out usable tokens. Legacy plain-token rows are still
 * honoured by tokenIsBlacklisted() until they expire.
 */
function TokenBlacklist($token)
{
    $user = null;
    $guardType = null;

    // Guard claim decides which table the id belongs to — a bare
    // guard()->check() resolves the same numeric id in the wrong table.
    $claim = tokenGuardClaim(is_string($token) ? $token : null);
    if ($claim === 'admin' && Auth::guard('admin')->check()) {
        $user = Auth::guard('admin')->user();
        $guardType = 'admin';
    } elseif ($claim === 'user' && Auth::guard('user')->check()) {
        $user = Auth::guard('user')->user();
        $guardType = 'user';
    }

    TokenBlacklist::create([
        'token' => hash('sha256', (string) $token),
        'user_id' => $user?->id,
        'user_type' => $guardType,
        'date' => Carbon::now(),
    ]);
}

function tokenIsBlacklisted(?string $token): bool
{
    if (!$token) {
        return false;
    }

    return TokenBlacklist::whereIn('token', [hash('sha256', $token), $token])->exists();
}

/**
 * True when the token was issued before the account's revocation point
 * (password reset/change sets tokens_valid_after) — revokes all old JWTs.
 */
function tokenIssuedBeforeRevocation(string $token, $user): bool
{
    $validAfter = $user->tokens_valid_after ?? null;
    if (!$validAfter) {
        return false;
    }

    try {
        $payload = JWTAuth::setToken($token)->getPayload();
        $iat = $payload->get('iat');
        // Tokens issued after the revocation point carry a 'tva' claim
        // (Tymon overwrites custom iat, so iat alone cannot distinguish a
        // fresh token from an old one issued in the same second).
        $tva = $payload->get('tva');
    } catch (\Throwable $e) {
        return true;
    }

    $validAfterTs = Carbon::parse($validAfter)->timestamp;
    if ($tva !== null && (int) $tva >= $validAfterTs) {
        return false;
    }

    return $iat === null || (int) $iat < $validAfterTs;
}

function validateRequest(array $data, array $rules)
{
    $validator = Validator::make($data, $rules);

    if ($validator->fails()) {
        return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
    }

    return null;
}

/** Clamp a client-supplied per_page to a sane range (#36). */
function clampedPerPage($value, int $default = 10, int $max = 100): int
{
    $perPage = (int) ($value ?? $default);
    if ($perPage < 1) {
        $perPage = $default;
    }

    return min($perPage, $max);
}

/** Escape LIKE wildcards in user search input (#36). */
function escapeLike(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

/** Canonical frontend (portal) base URL from config/env (#48). */
function frontendUrl(): string
{
    return rtrim((string) config('app.frontend_url', 'https://job.mustafiz.org'), '/');
}

/** Canonical dashboard base URL from config/env (#48). */
function dashboardUrl(): string
{
    return rtrim((string) config('app.dashboard_url', 'https://job-admin.mustafiz.org'), '/');
}

/**
 * Strip dangerous markup from stored rich text (#33 blog / job content):
 * script/iframe/object/embed/form/style/svg/math elements, on* handlers
 * and javascript:/data: URLs. Keeps ordinary formatting HTML.
 */
function sanitizeHtml(?string $html): ?string
{
    if ($html === null) {
        return null;
    }

    // DOM-based sanitizer (deep audit: regex version let unquoted and
    // entity-encoded javascript: URLs through). Dangerous elements are
    // removed, on* handlers stripped, and href/src-style attributes only
    // keep http/https/mailto/tel or relative URLs.
    $previous = libxml_use_internal_errors(true);
    $doc = new \DOMDocument();
    $doc->loadHTML(
        '<?xml encoding="UTF-8"><div id="__sanitize_root">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $root = $doc->getElementById('__sanitize_root');
    if (!$root) {
        return strip_tags($html);
    }

    $dangerous = ['script', 'iframe', 'object', 'embed', 'form', 'style',
        'svg', 'math', 'link', 'meta', 'base', 'title', 'noscript', 'template'];
    $urlAttrs = ['href', 'src', 'action', 'formaction', 'xlink:href', 'poster', 'cite', 'background'];

    $walk = function (\DOMNode $node) use (&$walk, $dangerous, $urlAttrs) {
        foreach (iterator_to_array($node->childNodes ?? []) as $child) {
            if ($child instanceof \DOMElement) {
                if (in_array(strtolower($child->tagName), $dangerous, true)) {
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes ?? []) as $attr) {
                    $name = strtolower($attr->name);
                    if (str_starts_with($name, 'on') || $name === 'style' || $name === 'srcset') {
                        $child->removeAttribute($attr->name);
                        continue;
                    }
                    if (in_array($name, $urlAttrs, true)) {
                        // Browsers ignore whitespace/control chars inside
                        // the scheme, so strip them before checking.
                        $value = preg_replace('/[\x00-\x20\x7F]/', '', html_entity_decode($attr->value, ENT_QUOTES, 'UTF-8'));
                        if (preg_match('~^(https?://|mailto:|tel:|/|#|\?)~i', $value)
                            || !preg_match('~^[a-z][a-z0-9+.-]*:~i', $value)) {
                            $child->setAttribute($attr->name, $value);
                        } else {
                            $child->setAttribute($attr->name, '#');
                        }
                    }
                }
            }
            $walk($child);
        }
    };
    $walk($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }

    return $out;
}

/**
 * Failed attempts per account, whatever address they come from: 20 failures
 * in 15 minutes pause that account's sign-in (or code check).
 */
function accountAttemptKey(string $action, string $account): string
{
    return 'account-attempts:' . $action . ':' . sha1($account);
}

function accountLocked(string $action, string $account): bool
{
    return \Illuminate\Support\Facades\RateLimiter::tooManyAttempts(accountAttemptKey($action, $account), 20);
}

function recordAccountFailure(string $action, string $account): void
{
    \Illuminate\Support\Facades\RateLimiter::hit(accountAttemptKey($action, $account), 900);
}

/**
 * Issue a JWT whose iat is never before the account revocation point, so a
 * fresh login right after a password reset/change is not self-revoked.
 */
function issueToken($user, array $claims = []): string
{
    $validAfter = $user->tokens_valid_after ?? null;
    if ($validAfter) {
        // Mark this token as issued after the revocation point; see
        // tokenIssuedBeforeRevocation().
        $claims['tva'] = (string) \Carbon\Carbon::parse($validAfter)->timestamp;
    }

    $claims['guard'] = $user instanceof \App\Models\Admin ? 'admin' : 'user';
    return JWTAuth::fromUser($user, $claims);
}

/**
 * Guard claim from a JWT payload. Signature validity is enforced by the
 * Tymon guard when it resolves the user; this only reads the claim so a
 * user token can never be replayed against admin routes (same numeric
 * id exists in both tables) and vice versa.
 */
function tokenGuardClaim(?string $token): ?string
{
    if (!$token) {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    return is_array($payload) ? ($payload['guard'] ?? null) : null;
}

/** True only for a genuine admin token (guard claim + valid admin user). */
function isAdminRequest($request = null): bool
{
    $request = $request ?: request();
    return tokenGuardClaim($request->bearerToken()) === 'admin'
        && \Illuminate\Support\Facades\Auth::guard('admin')->check();
}

/** True only for a genuine user token (guard claim + valid user). */
function isUserRequest($request = null): bool
{
    $request = $request ?: request();
    return tokenGuardClaim($request->bearerToken()) === 'user'
        && \Illuminate\Support\Facades\Auth::guard('user')->check();
}
