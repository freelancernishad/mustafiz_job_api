@extends('emails.layouts.mustafiz')

@section('title', 'Review candidates for your hiring request')
@section('preheader', 'Candidates assigned by Mustafiz Foundation are ready for your review.')
@section('heading', 'Candidates ready for review')

@section('content')
    <p style="margin:0 0 16px 0;">Hello {{ $name ?? 'there' }},</p>

    <p style="margin:0 0 20px 0;">
        Our team has assigned candidates to your hiring request on <strong>Mustafiz Foundation Job Portal</strong>.
        Please review the details below:
    </p>

    @if(isset($jobSeekers) && count($jobSeekers) > 0)
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:16px 0 24px 0;border-collapse:collapse;font-size:14px;">
            <thead>
                <tr style="background-color:#f1f5f9;">
                    <th align="left" style="padding:10px 12px;border:1px solid #e2e8f0;color:#334155;">Candidate</th>
                    <th align="left" style="padding:10px 12px;border:1px solid #e2e8f0;color:#334155;">Email</th>
                </tr>
            </thead>
            <tbody>
                @foreach($jobSeekers as $seeker)
                    <tr>
                        <td style="padding:10px 12px;border:1px solid #e2e8f0;color:#1e293b;">{{ $seeker->user->name ?? $seeker->name ?? 'Candidate' }}</td>
                        <td style="padding:10px 12px;border:1px solid #e2e8f0;color:#475569;">{{ $seeker->user->email ?? $seeker->email ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p style="margin:0;font-size:14px;color:#64748b;">
        Questions or feedback? Contact our team anytime at
        <a href="mailto:info@mustafiz.org" style="color:#0f5132;font-weight:600;text-decoration:underline;">info@mustafiz.org</a>.
    </p>
@endsection
