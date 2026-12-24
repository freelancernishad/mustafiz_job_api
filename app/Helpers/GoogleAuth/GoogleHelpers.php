<?php

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Google sign-in (#13).
 *
 * The access token is verified with Google's tokeninfo endpoint and its
 * audience must match our own GOOGLE_CLIENT_ID (when configured — set it
 * in production; without it we still require a verified email but cannot
 * bind the token to this app, which is logged). email_verified must be
 * true. The token travels in the Authorization header, never the query
 * string. Profile rows are created when missing.
 */
function handleGoogleAuth(Request $request)
{
    $validator = Validator::make($request->all(), [
        'access_token' => 'required|string',
        'active_profile' => 'required|in:JobSeeker,Employer',
    ]);

    if ($validator->fails()) {
        return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
    }

    try {
        $clientId = config('services.google.client_id');
        if (!$clientId) {
            // Fail closed (#13): without our client id we cannot bind the
            // Google token to this app — any app's token would be accepted.
            Log::error('GOOGLE_CLIENT_ID is not configured; Google sign-in disabled.');
            return response()->json(['success' => false, 'message' => 'Google sign-in is not configured.'], 503);
        }

        $tokenInfo = Http::withToken($request->access_token)
            ->acceptJson()
            ->get('https://oauth2.googleapis.com/tokeninfo');

        if ($tokenInfo->failed()) {
            return response()->json(['success' => false, 'message' => 'Invalid access token.'], 401);
        }

        $info = $tokenInfo->json();
        $audience = $info['audience'] ?? $info['aud'] ?? $info['issued_to'] ?? null;
        if (!$audience || !hash_equals((string) $clientId, (string) $audience)) {
            return response()->json(['success' => false, 'message' => 'Invalid access token for this application.'], 401);
        }

        $response = Http::withToken($request->access_token)
            ->acceptJson()
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        if ($response->failed() || empty($response['email'])) {
            return response()->json(['success' => false, 'message' => 'Invalid access token.'], 401);
        }

        $userData = $response->json();
        $emailVerified = $userData['email_verified'] ?? $info['email_verified'] ?? false;
        if (!($emailVerified === true || $emailVerified === 'true')) {
            return response()->json(['success' => false, 'message' => 'Your Google email is not verified.'], 403);
        }

        $userData['email'] = strtolower(trim((string) $userData['email']));
        $user = User::where('email', $userData['email'])->first();

        if (!$user) {
            $user = new User([
                'name' => $userData['name'] ?? explode('@', $userData['email'])[0],
                'email' => $userData['email'],
                'password' => Hash::make(Str::random(32)),
                'active_profile' => $request->active_profile,
            ]);
            $user->email_verified_at = now();
            $user->save();
        } elseif (!$user->email_verified_at) {
            // Nobody proved ownership of this address before now, so a password
            // set earlier may belong to someone else: drop it and old sessions.
            $user->forceFill([
                'email_verified_at' => now(),
                'password' => Hash::make(Str::random(40)),
                'tokens_valid_after' => now()->addSecond(),
                'otp' => null,
                'otp_expires_at' => null,
            ])->save();
        }

        // Ensure the profile row for the account's active profile exists.
        if ($user->active_profile === 'Employer') {
            $user->employer()->firstOrCreate(['user_id' => $user->id]);
            $profile = $user->employer;
        } else {
            if (!$user->jobSeeker) {
                $user->jobSeeker()->create(['user_id' => $user->id, 'join_date' => now()]);
            }
            $profile = $user->jobSeeker;
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged in successfully.',
            'token' => issueToken($user, ['guard' => 'user']),
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'email_verified' => true,
                'active_profile' => $user->active_profile,
                'profile' => $profile,
            ],
        ], 200);
    } catch (\Throwable $e) {
        Log::error('Google auth failed: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'An error occurred during authentication.',
        ], 500);
    }
}

/**
 * Lower-cased, verified email behind a Google access token issued for this
 * app, or null. Used to confirm identity when the user has no password.
 */
function googleVerifiedEmail(string $accessToken): ?string
{
    $clientId = (string) config('services.google.client_id');
    if ($clientId === '' || $accessToken === '') {
        return null;
    }

    try {
        $info = Http::withToken($accessToken)->acceptJson()->get('https://oauth2.googleapis.com/tokeninfo');
        $audience = (string) ($info['audience'] ?? $info['aud'] ?? $info['issued_to'] ?? '');
        if ($info->failed() || !hash_equals($clientId, $audience)) {
            return null;
        }
        $profile = Http::withToken($accessToken)->acceptJson()->get('https://www.googleapis.com/oauth2/v3/userinfo');
        $verified = $profile['email_verified'] ?? $info['email_verified'] ?? false;
        if ($profile->failed() || empty($profile['email']) || !($verified === true || $verified === 'true')) {
            return null;
        }
        return strtolower(trim((string) $profile['email']));
    } catch (\Throwable $e) {
        Log::warning('Google identity check failed: ' . $e->getMessage());
        return null;
    }
}
