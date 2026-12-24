<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\HiringConsultationRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class HiringConsultationRequestController extends Controller
{
    // Store a new hiring consultation request
    public function store(Request $request)
    {
        $user = Auth::guard('user')->user() ?: Auth::user();

        // Map camelCase fields to snake_case fields
        $mappings = [
            'fullName' => 'full_name',
            'phone' => 'phone_number',
            'companyName' => 'company_name',
            'industry' => 'industry_sector',
            'companySize' => 'company_size',
            'companyDescription' => 'company_description',
            'hiringNeeds' => 'hiring_needs',
            'positionsToFill' => 'number_of_positions',
            'urgency' => 'hiring_urgency',
            'preferredDate' => 'preferred_consultation_date',
            'additionalInfo' => 'additional_info',
        ];

        foreach ($mappings as $camel => $snake) {
            if ($request->has($camel) && !$request->has($snake)) {
                $request->merge([$snake => $request->input($camel)]);
            }
        }

        // Fallback to authenticated user info if not provided
        if ($user) {
            if (!$request->filled('full_name')) {
                $request->merge(['full_name' => $user->name]);
            }
            if (!$request->filled('email')) {
                $request->merge(['email' => $user->email]);
            }
            if (!$request->filled('phone_number')) {
                $request->merge(['phone_number' => $user->phone_number ?: $user->phone]);
            }

            // Fallback company details from employer profile if not provided
            if (!$request->filled('company_name')) {
                $employer = $user->employer;
                if ($employer) {
                    $request->merge([
                        'company_name' => $employer->company_name,
                        'company_size' => $employer->company_size,
                        'industry_sector' => $employer->industry,
                        'company_description' => $employer->company_description,
                    ]);
                }
            }
        }

        if ($user && $user->active_profile === 'JobSeeker' && !$user->employer) {
            return response()->json([
                'status' => false,
                'message' => 'Hiring consultation is available for employer accounts.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone_number' => 'nullable|string|max:30',
            'company_name' => 'nullable|string|max:255',
            'industry_sector' => 'nullable|string|max:255',
            'company_size' => 'nullable|string|max:100',
            'company_description' => 'nullable|string|max:5000',
            'hiring_needs' => 'required|string|max:5000',
            'number_of_positions' => 'required|integer|min:1|max:10000',
            'hiring_urgency' => 'required|string|max:100',
            'preferred_consultation_date' => 'nullable|date|after_or_equal:today',
            'additional_info' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation errors occurred.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $request->only([
            'full_name',
            'email',
            'phone_number',
            'company_name',
            'industry_sector',
            'company_size',
            'company_description',
            'hiring_needs',
            'number_of_positions',
            'hiring_urgency',
            'preferred_consultation_date',
            'additional_info',
        ]);

        $data['user_id'] = $user ? $user->id : null;
        $data['status'] = 'pending'; // default

        $consultation = HiringConsultationRequest::create($data);

        // Notify requester and admin
        try {
            $frontendUrl = frontendUrl();
            $details = [
                'Reference ID' => '#' . $consultation->id,
                'Company' => $consultation->company_name ?: 'Not specified',
                'Positions to Fill' => $consultation->number_of_positions,
                'Urgency' => $consultation->hiring_urgency,
                'Preferred Date' => $consultation->preferred_consultation_date ?: 'Flexible',
                'Phone' => $consultation->phone_number ?: 'Not provided',
            ];

            \Illuminate\Support\Facades\Mail::to($consultation->email)->send(new \App\Mail\MustafizNotificationMail(
                'Consultation request received (#' . $consultation->id . ')',
                'Hiring Consultation Confirmed',
                [
                    'Thank you for booking a hiring consultation with Mustafiz Foundation.',
                    'Our team will contact you shortly to confirm your consultation slot.',
                ],
                'there', // typed name/details are not repeated to an unverified address
                [],
                'Visit Employer Dashboard',
                $frontendUrl . '/employer'
            ));

            \Illuminate\Support\Facades\Mail::to(config('app.contact_email'))->send(new \App\Mail\MustafizNotificationMail(
                'New Consultation Request #' . $consultation->id . ' from ' . $consultation->full_name,
                'New Hiring Consultation Booked',
                [
                    'A new hiring consultation request has been submitted.',
                ],
                'Admin Team',
                array_merge(['Contact' => $consultation->full_name . ' (' . $consultation->email . ')'], $details)
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Consultation mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Hiring consultation request submitted successfully.',
            'data' => $consultation
        ], 201);
    }

    // List all requests for authenticated user
    public function index()
    {
        $user = Auth::guard('user')->user() ?? Auth::user();
        $perPage = clampedPerPage(request()->get('per_page'), 15);
        $requests = HiringConsultationRequest::with('user')->where('user_id', $user->id)
            ->latest()
            ->paginate($perPage);

        return response()->json($requests);
    }
}
