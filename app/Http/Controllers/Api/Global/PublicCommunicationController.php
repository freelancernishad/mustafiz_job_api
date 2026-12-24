<?php

namespace App\Http\Controllers\Api\Global;

use App\Http\Controllers\Controller;
use App\Mail\MustafizNotificationMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PublicCommunicationController extends Controller
{
    public function submitContact(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:50',
            'type' => 'nullable|string|max:100',
            'message' => 'required|string|min:5|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Please check your input fields.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $id = DB::table('contact_messages')->insertGetId([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'type' => $data['type'] ?? 'General Inquiry',
            'message' => $data['message'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $details = [
            'Name' => $data['name'],
            'Email' => $data['email'],
            'Phone' => $data['phone'] ?? 'Not provided',
            'Type' => $data['type'] ?? 'General Inquiry',
            'Message' => $data['message'],
        ];

        try {
            Mail::to($data['email'])->send(new MustafizNotificationMail(
                subject: 'We received your message — Mustafiz Foundation',
                heading: 'Thank you for contacting us',
                // Nothing the sender typed is repeated here: the address is not
                // verified, so this mail could go to a stranger.
                greetingName: 'there',
                paragraphs: [
                    'We have received your message and our team will respond as soon as possible.',
                    'If you did not contact us, you can ignore this email.',
                ]
            ));
            Mail::to(config('app.contact_email'))->send(new MustafizNotificationMail(
                subject: 'New contact message from ' . $data['name'],
                heading: 'New contact inquiry',
                greetingName: 'Admin Team',
                paragraphs: [
                    'A new message was submitted through the Mustafiz Foundation contact form.',
                ],
                details: $details
            ));
        } catch (\Throwable $e) {
            \Log::warning('Contact email failed: ' . $e->getMessage());
        }

        return response()->json([
            'status' => true,
            'message' => 'Thank you! Your message has been received and a confirmation email has been sent.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function subscribeNewsletter(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Please enter a valid email address.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim($request->input('email')));
        $existing = DB::table('newsletter_subscribers')->where('email', $email)->first();

        if ($existing && $existing->status === 'subscribed') {
            return response()->json([
                'status' => true,
                'already_subscribed' => true,
                'message' => 'You are already subscribed to our newsletter.',
            ], 200);
        }

        $token = Str::random(40);
        if ($existing) {
            DB::table('newsletter_subscribers')->where('id', $existing->id)->update([
                'status' => 'subscribed',
                'unsubscribe_token' => hash('sha256', $token),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('newsletter_subscribers')->insert([
                'email' => $email,
                'status' => 'subscribed',
                'unsubscribe_token' => hash('sha256', $token),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $apiBase = rtrim((string) config('app.url', 'https://mustafiz.org'), '/');
        $unsubscribeUrl = $apiBase . '/api/global/newsletter/unsubscribe?token=' . $token;

        try {
            Mail::to($email)->send(new MustafizNotificationMail(
                subject: 'Subscribed to Mustafiz Foundation updates',
                heading: 'Welcome to our newsletter',
                greetingName: 'Subscriber',
                paragraphs: [
                    'Thank you for subscribing to Mustafiz Foundation updates. You will receive news about career pathways, open roles, and community initiatives.',
                ],
                ctaText: 'Unsubscribe',
                ctaUrl: $unsubscribeUrl
            ));
        } catch (\Throwable $e) {
            \Log::warning('Newsletter email failed: ' . $e->getMessage());
        }

        return response()->json([
            'status' => true,
            'already_subscribed' => false,
            'message' => 'Subscribed successfully! Please check your email for confirmation.',
        ], 201);
    }

    public function unsubscribeNewsletter(Request $request)
    {
        $token = (string) $request->query('token', '');
        if ($token === '') {
            return response()->json(['status' => false, 'message' => 'Invalid unsubscribe token.'], 400);
        }

        $row = DB::table('newsletter_subscribers')->where('unsubscribe_token', hash('sha256', $token))->first()
            ?? DB::table('newsletter_subscribers')->where('unsubscribe_token', $token)->first();
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Subscription not found or already removed.'], 404);
        }

        DB::table('newsletter_subscribers')->where('id', $row->id)->update([
            'status' => 'unsubscribed',
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'You have been unsubscribed from Mustafiz Foundation updates.',
        ], 200);
    }
}
