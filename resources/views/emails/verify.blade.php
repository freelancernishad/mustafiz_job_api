@extends('emails.layouts.mustafiz')

@section('title', 'Verify your Mustafiz Foundation email address')
@section('preheader', 'Confirm your email address to activate your Mustafiz Foundation account.')
@section('heading', 'Confirm your email address')

@section('content')
    <p style="margin:0 0 16px 0;">Hello {{ $user->name ?? 'there' }},</p>

    <p style="margin:0 0 24px 0;">
        Welcome to <strong>Mustafiz Foundation Job Portal</strong>.
        Please confirm your email address by clicking the button below.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;">
        <tr>
            <td align="center" style="border-radius:6px;background-color:#0f5132;">
                <a href="{{ $verify_url }}" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:6px;">
                    Verify Email Address
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 12px 0;font-size:14px;color:#475569;">
        If the button does not work, copy and paste this link into your browser:<br>
        <a href="{{ $verify_url }}" target="_blank" style="color:#0f5132;word-break:break-all;">{{ $verify_url }}</a>
    </p>

    <p style="margin:0;font-size:14px;color:#64748b;">
        If you did not create an account, you can safely ignore this email.
    </p>
@endsection
