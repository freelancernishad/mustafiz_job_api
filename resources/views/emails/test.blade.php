@extends('emails.layouts.mustafiz')

@section('title', 'Mustafiz Foundation Email Test')
@section('preheader', 'SMTP delivery test from Mustafiz Foundation Job Portal.')
@section('heading', 'SMTP delivery verified')

@section('content')
    <p style="margin:0 0 16px 0;">Hello,</p>
    <p style="margin:0;">
        This is a test email confirming that transactional email delivery from
        <strong>Mustafiz Foundation Job Portal</strong> is working properly.
    </p>
@endsection
