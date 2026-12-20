@extends('emails.layouts.mustafiz')

@section('title', 'Your Mustafiz Foundation verification code')
@section('preheader', 'Your verification code is ' . $otp . '. It is valid for 10 minutes.')
@section('heading', 'Verify your email address')

@section('content')
    @php
        $formattedOtp = trim(chunk_split((string) $otp, 3, ' '));
    @endphp

    <p style="margin:0 0 16px 0;">Hello,</p>

    <p style="margin:0 0 20px 0;">
        Thank you for registering with <strong>Mustafiz Foundation Job Portal</strong>.
        Please use the verification code below to confirm your email address and activate your account.
    </p>

    <!-- OTP Box -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:24px 0;">
        <tr>
            <td align="center" style="background-color:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:22px 16px;">
                <p style="margin:0 0 8px 0;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:#0f5132;">
                    Your verification code
                </p>
                <div class="otp-code" style="font-family:'Courier New',Courier,monospace;font-size:36px;font-weight:800;letter-spacing:8px;color:#0f5132;line-height:1.2;">
                    {{ $formattedOtp }}
                </div>
                <p style="margin:10px 0 0 0;font-size:13px;font-weight:600;color:#166534;">
                    Valid for 10 minutes
                </p>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 12px 0;font-size:14px;color:#475569;">
        <strong>Security notice:</strong> Do not share this code with anyone. Mustafiz Foundation will never ask you for your verification code by phone or message.
    </p>

    <p style="margin:0;font-size:14px;color:#64748b;">
        If you did not create an account or request this code, you can safely ignore this email. Need help? Email us at
        <a href="mailto:info@mustafiz.org" style="color:#0f5132;font-weight:600;text-decoration:underline;">info@mustafiz.org</a>.
    </p>
@endsection
