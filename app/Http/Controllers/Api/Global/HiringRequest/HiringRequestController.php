<?php

namespace App\Http\Controllers\Api\Global\HiringRequest;

use Carbon\Carbon;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\HiringRequest;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;

class HiringRequestController extends Controller
{




    public function store(Request $request)
    {
        $rules = [
            'selected_industry' => 'nullable|string|max:255',
            'selected_categories' => 'nullable|array|max:50',
            'selected_categories.*.id' => 'nullable|integer|exists:job_categories,id',
            'selected_categories.*.name' => 'nullable|string|max:255',
            'selected_categories.*.parent_id' => 'nullable|integer',
            'selected_categories.*.number_of_employee' => 'nullable|integer|min:1',
            'job_descriptions' => 'nullable|array|max:50',
            'job_descriptions.*.title' => 'nullable|string|max:255',
            'job_descriptions.*.description' => 'nullable|string|max:10000',
            'is_use_my_current_company_location' => 'nullable|boolean',
            'job_location' => 'nullable|array',
            'job_location.job_location_country' => 'nullable|string|max:255',
            'job_location.job_location_state' => 'nullable|string|max:255',
            'job_location.job_location_zipcode' => 'nullable|string|max:20',
            'job_location.job_location_full_address' => 'nullable|string|max:255',
            'years_of_experience' => 'nullable|string|max:255',
            'reason_for_hire' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:5000',
            'hire_for_my_current_company' => 'nullable|boolean',
            'company_info' => 'nullable|array',
            'company_info.name' => 'nullable|string|max:255',
            'company_info.size' => 'nullable|string|max:255',
            'company_info.industry' => 'nullable|string|max:255',
            'company_info.description' => 'nullable|string|max:5000',
            'total_hours' => 'nullable|integer|min:1|max:100000',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'model_name' => 'nullable|string|in:permanent,bulk,contract-based,hourly,consultation',


            // For permanent hiring
            'expected_joining_date' => 'nullable|date',
            'min_yearly_salary' => 'nullable|numeric|min:0|max:99999999',
            // Accept both spellings (#46/#60): DB column is mix_yearly_salary.
            'mix_yearly_salary' => 'nullable|numeric|min:0|max:99999999|gte:min_yearly_salary',
            'max_yearly_salary' => 'nullable|numeric|min:0|max:99999999|gte:min_yearly_salary',
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation errors occurred.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = Auth::guard('user')->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'status' => false,
                'message' => 'Unauthorized access. Please login first.',
            ], 401);
        }

        // Only employers create hiring requests (#30).
        if ($user->active_profile !== 'Employer') {
            return response()->json([
                'success' => false,
                'status' => false,
                'message' => 'Only employer accounts can create hiring requests.',
            ], 403);
        }

        $job_location = $request->job_location;

        if ($request->is_use_my_current_company_location) {
            $job_location = [
                'job_location_country' => $user->country,
                'job_location_state' => $user->state,
                'job_location_zipcode' => $user->zip_code,
                'job_location_full_address' => $user->full_address,
            ];
        }

        $company_info = $request->company_info;

        if ($request->hire_for_my_current_company) {
            $employer = $user->employer; // Make sure user has 'employer' relationship

            if ($employer) {
                $company_info = [
                    'name' => $employer->company_name,
                    'size' => $employer->company_size,
                    'industry' => $employer->industry,
                    'description' => $employer->company_description,
                ];
            } else {
                return response()->json([
                    'status' => false,
                    'message' => 'Employer profile not found. Please update your employer profile first.',
                ], 404);
            }
        }

        $hiringRequest = HiringRequest::create([
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone_number,
            'selected_industry' => $request->selected_industry,
            'selected_categories' => $request->selected_categories,
            'job_descriptions' => collect($request->job_descriptions ?? [])->map(fn ($d) => is_array($d) ? array_merge($d, ['description' => sanitizeHtml($d['description'] ?? null)]) : $d)->all(),
            'is_use_my_current_company_location' => (bool) $request->is_use_my_current_company_location,
            'job_location' => $job_location,
            'years_of_experience' => $request->years_of_experience,
            'reason_for_hire' => $request->reason_for_hire,
            'note' => $request->note,
            'hire_for_my_current_company' => (bool) $request->hire_for_my_current_company,
            'company_info' => $company_info,
            'total_hours' => $request->total_hours,
            'start_date' => $request->start_date ? Carbon::parse($request->start_date)->format('Y-m-d H:i:s') : null,
            'end_date' => $request->end_date ? Carbon::parse($request->end_date)->format('Y-m-d H:i:s') : null,
            'model_name' => $request->model_name,



            'expected_joining_date' => $request->expected_joining_date ? Carbon::parse($request->expected_joining_date)->format('Y-m-d H:i:s') : null,
            'min_yearly_salary' => $request->min_yearly_salary,
            'mix_yearly_salary' => $request->input('mix_yearly_salary') ?? $request->input('max_yearly_salary'),

        ]);

        // Notify employer and admin
        try {
            $frontendUrl = frontendUrl();
            $categorySummary = collect($request->selected_categories ?? [])
                ->map(fn ($c) => is_array($c) ? ($c['name'] ?? '') : (string) $c)
                ->filter()
                ->implode(', ') ?: 'Not specified';
            $details = [
                'Request ID' => '#' . $hiringRequest->id,
                'Industry' => $hiringRequest->selected_industry ?: 'Not specified',
                'Categories' => $categorySummary,
                'Model' => $hiringRequest->model_name ?: 'Standard',
                'Status' => 'Pending',
            ];

            \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\MustafizNotificationMail(
                'Hiring request received (#' . $hiringRequest->id . ')',
                'Hiring Request Received',
                [
                    'Thank you for submitting your hiring request with Mustafiz Foundation.',
                    'Our staffing team has received your request and will review available candidates shortly.',
                ],
                $user->name ?: 'there',
                $details,
                'View Hiring Requests',
                $frontendUrl . '/employer'
            ));

            \Illuminate\Support\Facades\Mail::to(config('app.contact_email'))->send(new \App\Mail\MustafizNotificationMail(
                'New Hiring Request #' . $hiringRequest->id . ' from ' . ($user->name ?: $user->email),
                'New Hiring Request Submitted',
                [
                    'A new employer hiring request has been submitted on the Mustafiz Foundation Job Portal.',
                ],
                'Admin Team',
                array_merge(['Employer' => $user->name . ' (' . $user->email . ')'], $details)
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Hiring request mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'status' => true,
            'message' => 'Hiring request submitted successfully!',
            'data' => $hiringRequest,
        ], 201);
    }

    public function getJobSeekersByHiringRequest($hiringRequestId)
    {
        // Owner only, limited candidate fields — no phone/resume/token (#7).
        $hiringRequest = HiringRequest::where('id', $hiringRequestId)
            ->where('user_id', Auth::guard('user')->id())
            ->first();

        if (!$hiringRequest) {
            return response()->json([
                'success' => false,
                'status' => false,
                'message' => 'Hiring Request not found.',
            ], 404);
        }

        $jobSeekers = $hiringRequest->jobSeekers()
            ->select('job_seekers.id', 'job_seekers.user_id', 'job_seekers.member_id',
                'job_seekers.location', 'job_seekers.city', 'job_seekers.country',
                'job_seekers.skills', 'job_seekers.language', 'job_seekers.education',
                'job_seekers.on_call_status', 'job_seekers.join_date')
            ->get();

        return response()->json([
            'success' => true,
            'status' => true,
            'message' => 'Job seekers fetched successfully.',
            'data' => $jobSeekers,
            'job_seekers' => $jobSeekers,
        ], 200);
    }
}
