@extends('emails.layouts.mustafiz')

@section('title', 'Reset your Mustafiz Foundation password')
@section('preheader', 'Reset your Mustafiz Foundation Job Portal password using the link inside.')
@section('heading', 'Reset your password')

@section('content')
    <p style="margin:0 0 16px 0;">Hello {{ $user->name ?? 'there' }},</p>

    <p style="margin:0 0 24px 0;">
        We received a request to reset the password for your <strong>Mustafiz Foundation Job Portal</strong> account.
        Click the button below to choose a new password.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;">
        <tr>
            <td align="center" style="border-radius:6px;background-color:#0f5132;">
                <a href="{{ $resetUrl }}" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:6px;">
                    Reset Password
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 12px 0;font-size:14px;font-weight:600;color:#166534;">
        This reset link is valid for 60 minutes.
    </p>

    <p style="margin:0 0 12px 0;font-size:14px;color:#475569;">
        If the button does not work, copy and paste this link into your browser:<br>
        <a href="{{ $resetUrl }}" target="_blank" style="color:#0f5132;word-break:break-all;">{{ $resetUrl }}</a>
    </p>

    <p style="margin:0;font-size:14px;color:#64748b;">
        If you did not request a password reset, no action is needed. Your password will remain unchanged. Need help? Email us at
        <a href="mailto:info@mustafiz.org" style="color:#0f5132;font-weight:600;text-decoration:underline;">info@mustafiz.org</a>.
    </p>
@endsection
