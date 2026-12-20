@extends('emails.layouts.mustafiz')

@section('title', $emailSubject)
@section('preheader', $preheader)
@section('heading', $heading)

@section('content')
    <p style="margin:0 0 16px 0;">Hello {{ $greetingName }},</p>

    @foreach($paragraphs as $p)
        <p style="margin:0 0 16px 0;">{{ $p }}</p>
    @endforeach

    @if(!empty($details))
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:20px 0 24px 0;border-collapse:collapse;font-size:14px;">
            <tbody>
                @foreach($details as $label => $value)
                    <tr>
                        <td style="padding:10px 12px;border:1px solid #e2e8f0;background-color:#f8fafc;font-weight:600;color:#334155;width:38%;">{{ $label }}</td>
                        <td style="padding:10px 12px;border:1px solid #e2e8f0;color:#1e293b;">{{ $value }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($ctaText && $ctaUrl)
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;">
            <tr>
                <td align="center" style="border-radius:6px;background-color:#0f5132;">
                    <a href="{{ $ctaUrl }}" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:6px;">
                        {{ $ctaText }}
                    </a>
                </td>
            </tr>
        </table>
    @endif

    <p style="margin:0;font-size:14px;color:#64748b;">
        Questions? Email us at
        <a href="mailto:info@mustafiz.org" style="color:#0f5132;font-weight:600;text-decoration:underline;">info@mustafiz.org</a>.
    </p>
@endsection
