<?php

namespace App\Http\Controllers\Api\Auth\User;

use Carbon\Carbon;
use App\Models\User;
use App\Models\JobSeeker;

use Illuminate\Support\Str;
use Illuminate\Http\Request;


use App\Mail\OtpNotification;
use App\Models\TokenBlacklist;

use Tymon\JWTAuth\Facades\JWTAuth;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Exceptions\JWTException;
use Illuminate\Validation\ValidationException;

class AuthUserController extends Controller
{
   /**
     * Register a new job seeker and send OTP for email verification.
     */
    public function register(Request $request)
    {
        if ($request->access_token) {
            return handleGoogleAuth($request);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'password' => 'required|string|min:8|confirmed',
            'active_profile' => 'required|in:JobSeeker,Employer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Emails are stored/looked up lower-cased so Case@x and case@x
        // cannot become two accounts (MySQL collation hid this, SQLite not).
        $request->merge(['email' => strtolower(trim((string) $request->email))]);

        // Reject placeholder / undeliverable email domains before creating user or sending OTP
        $emailDomain = strtolower((string) substr(strrchr($request->email, '@'), 1));
        $blockedDomains = ['example.com', 'example.org', 'example.net', 'test.com', 'localhost', 'invalid'];
        if (
            in_array($emailDomain, $blockedDomains, true) ||
            str_ends_with($emailDomain, '.invalid') ||
            str_ends_with($emailDomain, '.example')
        ) {
            return response()->json([
                'message' => 'Please use a real, deliverable email address (example/test domains are not allowed).',
                'errors' => [
                    'email' => ['Please use a real, deliverable email address (example/test domains are not allowed).'],
                ],
            ], 422);
        }

        // Same answer whether or not the email is known, so nobody can test
        // which addresses have an account. The owner is told by email.
        // Never issue a token here (#2 account takeover).
        $answer = response()->json([
            'success' => true,
            'message' => 'Registration successful. Please verify your email with the OTP sent to you.',
            'user' => [
                'name' => $request->name,
                'email' => $request->email,
                'phone_number' => null,
                'email_verified' => false,
                'active_profile' => $request->active_profile,
            ],
        ], 201);

        $existingUser = User::where('email', $request->email)->first();
        if ($existingUser && $existingUser->email_verified_at) {
            Mail::to($existingUser->email)->send(new \App\Mail\MustafizNotificationMail(
                'You already have a Mustafiz Foundation account',
                'You already have an account',
                [
                    'Someone tried to sign up with this email address, but it already has an account.',
                    'If this was you, please log in or use "Forgot password". Otherwise you can ignore this email.',
                ],
                'there',
                [],
                'Log in',
                frontendUrl() . '/login'
            ));
            return $answer;
        }

        $otp = (string) random_int(100000, 999999);

        // An address that was never verified has no proven owner. If a second
        // sign-up brings a different password, we cannot know which of the two
        // belongs to the person who will read the code, so neither may open the
        // account: it gets a random one and the owner picks a new password.
        $passwordConflict = $existingUser && !Hash::check($request->password, $existingUser->password);
        $user = $existingUser ?? new User();
        $user->fill([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($passwordConflict ? Str::random(40) : $request->password),
            'active_profile' => $request->active_profile,
        ]);
        $user->otp = Hash::make($otp);
        $user->otp_expires_at = now()->addMinutes(10);
        $user->otp_attempts = 0;
        $user->save();

        // 👉 If active_profile is JobSeeker, create related JobSeeker profile
        if ($user->active_profile === 'JobSeeker') {
            $this->createJobSeekerProfile($user);
        } elseif ($user->active_profile === 'Employer') {

            $this->createEmployerProfile($user);
        }

        Mail::to($user->email)->send(new OtpNotification($otp));
        if ($passwordConflict) {
            Mail::to($user->email)->send(new \App\Mail\MustafizNotificationMail(
                'Please choose a new password',
                'Please choose a new password',
                [
                    'Someone signed up with this email address more than once, using different passwords.',
                    'For your safety none of those passwords will work. After you confirm the code we sent you, use "Forgot password" to choose a new one.',
                ],
                'there',
                [],
                'Choose a password',
                frontendUrl() . '/forget-password'
            ));
        }

        // No usable token until the OTP is verified (#3). The verify-otp
        // endpoint (email + otp) returns the token.
        return $answer;
    }

    private function createJobSeekerProfile(User $user)
    {
        JobSeeker::firstOrCreate(['user_id' => $user->id], ['join_date' => now()]);
    }

    private function createEmployerProfile(User $user)
    {
        $user->employer()->firstOrCreate(['user_id' => $user->id]);
    }



    /**
     * Log in a job seeker only if email is verified.
     */
    public function login(Request $request)
    {
        if ($request->access_token) {
            return handleGoogleAuth($request);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
            'password' => 'required|string',

        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $email = strtolower(trim((string) $request->email));
        if (accountLocked('user-login', $email)) {
            return response()->json(['message' => 'Too many attempts. Please try again later.'], 429);
        }

        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            recordAccountFailure('user-login', $email);
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        if (!$user->email_verified_at) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your email before logging in.',
                'email' => $user->email,
                'email_verified' => false,
            ], 403);
        }

        try {
            $token = issueToken($user);
        } catch (JWTException $e) {
            return response()->json(['error' => 'Could not create token'], 500);
        }


        // Load the related profile (either JobSeeker or Employer)
        $profile = null;
        if ($user->active_profile === 'JobSeeker') {
            $profile = $user->jobSeeker;
        } elseif ($user->active_profile === 'Employer') {
            $profile = $user->employer;
        }

        return response()->json([
            'token' => $token,
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'email_verified' => (bool) $user->email_verified_at,
                'active_profile' => $user->active_profile,
                'profile' => $profile,
            ],
        ], 200);
    }





     /**
     * Verify OTP and activate the job seeker account.
     */
    public function verifyOtp(Request $request)
    {
        $otpInput = $request->input('otp', '');
        $cleanedOtp = is_scalar($otpInput) ? preg_replace('/\D+/', '', (string) $otpInput) : '';

        $validator = Validator::make(
            ['otp' => $cleanedOtp, 'email' => $request->input('email')],
            ['otp' => 'required|digits:6', 'email' => 'nullable|string|email']
        );
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a valid 6-digit OTP code.',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Primary contract: email + otp (unverified users hold no token).
        // Legacy bearer-token identification is still accepted for this
        // endpoint only; the token is useless on protected routes (#3).
        $user = null;
        $otpKey = strtolower(trim((string) $request->input('email', $request->ip())));
        // Counts wrong codes per address, also across newly requested codes.
        if (accountLocked('otp', $otpKey)) {
            return response()->json(['success' => false, 'message' => 'Too many incorrect attempts. Please try again later.'], 429);
        }
        $refuse = function () use ($otpKey) {
            recordAccountFailure('otp', $otpKey);
            return response()->json(['success' => false, 'message' => 'Invalid or expired OTP. Please request a new one.'], 400);
        };
        if ($request->filled('email')) {
            $user = User::where('email', strtolower(trim((string) $request->input('email'))))->first();
        } elseif ($request->bearerToken() && !tokenIsBlacklisted($request->bearerToken())) {
            try {
                $user = JWTAuth::setToken($request->bearerToken())->authenticate() ?: null;
            } catch (\Throwable $e) {
                $user = null;
            }
        }

        if (!$user || $user->email_verified_at) {
            return $refuse();
        }

        if (!$user->otp || !$user->otp_expires_at || Carbon::parse($user->otp_expires_at)->isPast()) {
            return $refuse();
        }

        if ((int) ($user->otp_attempts ?? 0) >= 5) {
            $user->forceFill(['otp' => null, 'otp_expires_at' => null])->save();
            return $refuse();
        }

        // Stored hashed (#11); legacy plaintext rows still compare safely.
        $otpMatches = str_starts_with((string) $user->otp, '$2y$') || str_starts_with((string) $user->otp, '$argon')
            ? Hash::check($cleanedOtp, $user->otp)
            : hash_equals((string) $user->otp, $cleanedOtp);

        if (!$otpMatches) {
            $user->increment('otp_attempts');
            if ((int) $user->otp_attempts >= 5) {
                $user->forceFill(['otp' => null, 'otp_expires_at' => null])->save();
            }
            return $refuse();
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'otp' => null,
            'otp_expires_at' => null,
            'otp_attempts' => 0,
        ])->save();

        try {
            $frontendUrl = frontendUrl();
            $dashboardPath = strtolower((string) $user->active_profile) === 'employer' ? '/employer' : '/dashboard';
            Mail::to($user->email)->send(new \App\Mail\MustafizNotificationMail(
                'Welcome to Mustafiz Foundation Job Portal',
                'Your account is verified!',
                [
                    'Your email address has been verified and your Mustafiz Foundation account is now active.',
                    'You can sign in to manage your profile, explore opportunities, and track your activity.',
                ],
                $user->name ?: 'there',
                [
                    'Account Role' => $user->active_profile ?: 'Member',
                    'Email' => $user->email,
                ],
                'Go to Dashboard',
                $frontendUrl . $dashboardPath
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Welcome mail failed: ' . $e->getMessage());
        }

        // Token is issued only now, after verification.
        $token = issueToken($user);
        $profile = $user->active_profile === 'Employer' ? $user->employer : $user->jobSeeker;

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully.',
            'token' => $token,
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'email_verified' => true,
                'active_profile' => $user->active_profile,
                'profile' => $profile,
            ],
        ], 200);
    }


    public function resendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        // Generic response either way — no account enumeration (#11/#21).
        $generic = response()->json([
            'success' => true,
            'message' => 'If this email is registered and not yet verified, a new OTP has been sent.',
        ], 200);

        $user = User::where('email', strtolower(trim((string) $request->email)))->first();
        if (!$user || $user->email_verified_at) {
            return $generic;
        }

        $otp = (string) random_int(100000, 999999);
        $user->forceFill([
            'otp' => Hash::make($otp),
            'otp_expires_at' => Carbon::now()->addMinutes(10),
            'otp_attempts' => 0,
        ])->save();

        Mail::to($user->email)->send(new OtpNotification($otp));

        return $generic;
    }



/**
     * Log out the authenticated job seeker.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout(Request $request)
    {
        // Get the Bearer token from the Authorization header
        $token = $request->bearerToken();

        // Check if the token is present
        if (!$token) {
            return response()->json([
                'success' => false,
                'message' => 'Token not provided.'
            ], 401);
        }

        // Proceed with token invalidation
        try {
            // Blacklist the token by storing it in the blacklist table
            TokenBlacklist($token);

            // Invalidate the token
            JWTAuth::setToken($token)->invalidate();

            return response()->json([
                'success' => true,
                'message' => 'Logged out successfully.'
            ], 200);
        } catch (JWTException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error while processing token.'
            ], 500);
        }
    }




     /**
     * Get the authenticated job seeker.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me(Request $request)
    {
        // Get the authenticated user
        $user = Auth::guard('api')->user() ?? Auth::guard('user')->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        // Load the related profile based on active_profile (either JobSeeker or Employer)
        $profile = null;
        if ($user->active_profile === 'JobSeeker') {
            $profile = $user->jobSeeker;  // Assuming there's a relationship method `jobSeeker()` on User model
        } elseif ($user->active_profile === 'Employer') {
            $profile = $user->employer;  // Assuming there's a relationship method `employer()` on User model
        }

        // Return the user data along with the profile
        return response()->json([
            'user' =>
            [
                'name' => $user->name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'email_verified' => (bool) $user->email_verified_at,
                'active_profile' => $user->active_profile, // 👈 return active_profile
            ],
            'profile' => $profile,  // Include the profile data (JobSeeker or Employer)
        ]);
    }




    /**
     * Change the password of the authenticated job seeker.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function changePassword(Request $request)
    {
        // Validate input using Validator
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        // Return validation errors if any
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        // Get the currently authenticated job seeker
        $user = Auth::guard('api')->user() ?? Auth::guard('user')->user();

        // Check if the current password matches
        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current password is incorrect.'
            ], 400);
        }

        $user->password = Hash::make($request->new_password);
        // Revoke every previously issued token; a fresh one is returned.
        $user->tokens_valid_after = now()->addSecond();
        $user->save();

        // Send password changed security email
        try {
            $frontendUrl = frontendUrl();
            Mail::to($user->email)->send(new \App\Mail\MustafizNotificationMail(
                'Your Mustafiz Foundation password was changed',
                'Security Alert: Password Changed',
                [
                    'This is a confirmation that the password for your Mustafiz Foundation Job Portal account was just updated.',
                    'If you did not make this change, please reset your password immediately and contact info@mustafiz.org.',
                ],
                $user->name ?: 'there',
                [
                    'Account' => $user->email,
                    'Changed At' => now()->format('M d, Y h:i A') . ' UTC',
                ],
                'Reset Password',
                $frontendUrl . '/forget-password'
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Password changed mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
            'token' => issueToken($user->fresh()),
        ], 200);
    }




    /**
     * Check if a JWT token is valid.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkToken(Request $request)
    {
        $token = $request->bearerToken(); // Get the token from the Authorization header

        if (!$token) {
            return response()->json(['message' => 'Token not provided.'], 400);
        }

        if (tokenIsBlacklisted($token)) {
            return response()->json(['message' => 'Token is invalid.'], 401);
        }
        try {
            $user = JWTAuth::setToken($token)->authenticate();
            if ($user && (empty($user->email_verified_at) || tokenIssuedBeforeRevocation($token, $user))) {
                return response()->json(['message' => 'Token is invalid.'], 401);
            }

            if (!$user) {
                return response()->json(['message' => 'Token is invalid or job seeker not found.'], 401);
            }

            return response()->json(["message"=>"Token is valid"], 200);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return response()->json(['message' => 'Token has expired.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return response()->json(['message' => 'Token is invalid.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return response()->json(['message' => 'Token is missing or invalid.'], 401);
        }
    }






    /**
     * Delete the authenticated user's own account (#61). Password
     * confirmation required; only the caller's account can be deleted.
     * Related profile rows are removed; financial/hiring records that
     * reference the user are kept where the schema requires them, with
     * personal identifiers scrubbed on the user row if deletion is blocked.
     */
    public function deleteAccount(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required_without:access_token|nullable|string',
            // People who only use Google have no password: a fresh Google
            // sign-in with the same email confirms them instead.
            'access_token' => 'required_without:password|nullable|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $user = Auth::guard('user')->user();
        $confirmed = $user && ($request->filled('password')
            ? Hash::check($request->password, $user->password)
            : googleVerifiedEmail((string) $request->access_token) === strtolower($user->email));
        if (!$confirmed) {
            return response()->json(['success' => false, 'message' => $request->filled('password')
                ? 'Password is incorrect.' : 'Google sign-in does not match this account.'], 403);
        }

        $token = $request->bearerToken();

        \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            $user->jobSeeker()?->delete();
            $user->employer()?->delete();
            // Scrub + delete. If FK constraints from retained business
            // records block the delete, fall back to anonymising the row
            // so the person can no longer sign in and PII is gone.
            try {
                $user->delete();
            } catch (\Throwable $e) {
                $user->forceFill([
                    'name' => 'Deleted user',
                    'email' => 'deleted-' . $user->id . '-' . \Illuminate\Support\Str::random(8) . '@deleted.invalid',
                    'phone_number' => null,
                    'profile_picture' => null,
                    'password' => Hash::make(\Illuminate\Support\Str::random(40)),
                    'otp' => null,
                    'otp_expires_at' => null,
                    'tokens_valid_after' => now()->addDay(),
                ])->save();
            }
        });

        if ($token) {
            TokenBlacklist($token);
            try {
                JWTAuth::setToken($token)->invalidate();
            } catch (\Throwable $e) {
            }
        }

        return response()->json(['success' => true, 'message' => 'Your account has been deleted.'], 200);
    }
}
