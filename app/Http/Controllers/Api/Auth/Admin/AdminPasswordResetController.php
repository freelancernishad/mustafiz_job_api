<?php

namespace App\Http\Controllers\Api\Auth\Admin;

use App\Models\Admin;
use Illuminate\Http\Request;
use App\Mail\PasswordResetMail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;

class AdminPasswordResetController extends Controller
{
    /**
     * Generic response whether or not the account exists (#12 enumeration).
     * The reset link always points at our configured frontend/dashboard —
     * a client-supplied redirect_url is never used (token leak).
     */
    public function sendResetLinkEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $generic = response()->json([
            'success' => true,
            'message' => 'If an account exists for this email, a password reset link has been sent.',
        ], 200);

        $account = Admin::where('email', strtolower(trim((string) $request->input('email'))))->first();
        if (!$account) {
            return $generic;
        }

        $resetUrlBase = dashboardUrl() . '/reset-password';
        Password::broker('admins')->sendResetLink(
            $request->only('email'),
            function ($user, $token) use ($resetUrlBase) {
                $resetUrl = $resetUrlBase . '?token=' . urlencode($token) . '&email=' . urlencode($user->email);
                Mail::to($user->email)->send(new PasswordResetMail($user, $resetUrl));
            }
        );

        return $generic;
    }

    public function reset(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|confirmed|min:8',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $response = Password::broker('admins')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                // Revoke all previously issued JWTs.
                $user->tokens_valid_after = now()->addSecond();
                $user->save();
                event(new PasswordReset($user));
            }
        );

        return $response == Password::PASSWORD_RESET
            ? response()->json(['success' => true, 'message' => 'Password has been reset successfully.'])
            : response()->json(['success' => false, 'message' => 'This password reset link is invalid or has expired.'], 422);
    }
}
