<?php

namespace App\Http\Controllers\Api\Admin\JobSeeker;

use Stripe\Stripe;
use App\Models\PostJob;
use App\Models\JobSeeker;
use App\Models\AppliedJob;
use Illuminate\Http\Request;
use Stripe\Checkout\Session;
use App\Models\HiringRequest;
use App\Mail\ReviewRequestMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Mail;
use App\Mail\HiringRequestPaymentMail;
use Illuminate\Support\Facades\Validator;

class JobSeekerHiringRequestController extends Controller
{
    // Get all HiringRequests with related JobSeekers
public function index(Request $request)
{
    $perPage = (int) $request->input('per_page', 10);
    if ($perPage < 1 || $perPage > 100) {
        $perPage = 10;
    }
    $status = $request->input('status');
    $search = escapeLike(trim((string) $request->input('search', '')));
    $userId = $request->input('user_id');
    $allowedSorts = ['created_at', 'updated_at', 'id', 'status'];
    $sortBy = in_array($request->input('sort_by'), $allowedSorts, true) ? $request->input('sort_by') : 'created_at';
    $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

    $query = HiringRequest::with([
        'review',
        'AssignedJobSeekers' => function ($query) {
            $query->select('job_seekers.id', 'users.name as job_seeker_name', 'users.email as job_seeker_email', 'job_seekers.member_id')
                ->join('users', 'users.id', '=', 'job_seekers.user_id')
                ->withPivot('hourly_rate', 'total_hours', 'total_amount');
        }
    ]);

    if (!empty($status) && $status !== 'all') {
        $query->where('status', $status);
    }

    if ($search !== '') {
        $query->where(function ($q) use ($search) {
            $q->where('name', 'like', '%' . $search . '%')
              ->orWhere('email', 'like', '%' . $search . '%')
              ->orWhere('selected_industry', 'like', '%' . $search . '%')
              ->orWhere('reason_for_hire', 'like', '%' . $search . '%')
              ->orWhere('id', $search);
        });
    }

    if (isAdminRequest($request)) {
        if (!empty($userId)) {
            $query->where('user_id', $userId);
        }
    } else if (isUserRequest($request)) {
        $query->where('user_id', auth()->guard('user')->id());
    } else {
        // Neither a genuine admin nor user token: see nothing.
        $query->whereRaw('1 = 0');
    }

    $query->orderBy($sortBy, $sortOrder);

    $HiringRequests = $query->paginate($perPage);

    // Matched counts for the whole page in two queries (#40 N+1: this was
    // 2 queries per row via matchedJobSeekers(), plus review appends).
    $assignedIds = DB::table('hiring_request_job_seeker')
        ->join('hiring_requests', 'hiring_requests.id', '=', 'hiring_request_job_seeker.hiring_request_id')
        ->where('hiring_requests.status', '!=', 'completed')
        ->where('hiring_request_job_seeker.status', 'assigned')
        ->pluck('hiring_request_job_seeker.job_seeker_id')->unique()->all();
    $categoryCounts = DB::table('applied_jobs')
        ->where('status', 'approved')
        ->whereNotIn('job_seeker_id', $assignedIds ?: [0])
        ->selectRaw('category, COUNT(DISTINCT job_seeker_id) as cnt')
        ->groupBy('category')->pluck('cnt', 'category');
    $HiringRequests->getCollection()->transform(function ($hiringRequest) use ($categoryCounts) {
        $names = collect(is_string($hiringRequest->selected_categories)
            ? json_decode($hiringRequest->selected_categories, true)
            : ($hiringRequest->selected_categories ?? []))
            ->pluck('name')->filter()->unique();
        // Single-category requests are exact; multi-category sums the
        // per-category counts (a seeker approved in two categories may be
        // counted twice — acceptable for a dashboard hint, and the exact
        // list is available via available-job-seekers).
        $hiringRequest->matched_job_seekers_count = (int) $names
            ->sum(fn ($name) => (int) ($categoryCounts[$name] ?? 0));
        return $hiringRequest;
    });

    return response()->json($HiringRequests);
}








    // Show a specific HiringRequest with JobSeekers
public function show($id)
{
    $hiringRequest = HiringRequest::with('jobSeekers.user', 'user.employer')->find($id);

    if (!$hiringRequest) {
        return response()->json(['message' => 'Hiring request not found'], 404);
    }

    $user = $hiringRequest->user;
    $employer = $user->employer ?? null;

    return response()->json([
            'id' => $hiringRequest->id,
            // Deep-test integration: quote prefill fields dashboard needs.
            'name' => $hiringRequest->name,
            'email' => $hiringRequest->email,
            'phone' => $hiringRequest->phone,
            'how_did_you_hear' => $hiringRequest->how_did_you_hear,
            'event_date' => $hiringRequest->event_date,
            'start_time' => $hiringRequest->start_time,
            'categories' => $hiringRequest->categories,
            'number_of_guests' => $hiringRequest->number_of_guests,
            'event_location' => $hiringRequest->event_location,
            'event_details' => $hiringRequest->event_details,
            'area' => $hiringRequest->area,
            'budget' => $hiringRequest->budget,
            'selected_industry' => $hiringRequest->selected_industry,
            'selected_categories' => $hiringRequest->selected_categories,
            'job_descriptions' => $hiringRequest->job_descriptions,
            'is_use_my_current_company_location' => $hiringRequest->is_use_my_current_company_location,
            'job_location' => $hiringRequest->job_location,
            'years_of_experience' => $hiringRequest->years_of_experience,
            'reason_for_hire' => $hiringRequest->reason_for_hire,
            'note' => $hiringRequest->note,
            'hire_for_my_current_company' => $hiringRequest->hire_for_my_current_company,
            'company_info' => $hiringRequest->company_info,
            'expected_joining_date' => $hiringRequest->expected_joining_date,
            'type_of_hiring' => $hiringRequest->type_of_hiring,
            'model_name' => $hiringRequest->model_name,
            'min_yearly_salary' => $hiringRequest->min_yearly_salary,
            'mix_yearly_salary' => $hiringRequest->mix_yearly_salary,
            'max_yearly_salary' => $hiringRequest->mix_yearly_salary,
            'total_hours' => $hiringRequest->total_hours,
            'start_date' => $hiringRequest->start_date,
            'end_date' => $hiringRequest->end_date,
            'status' => $hiringRequest->status,
            'created_at' => $hiringRequest->created_at,
            'updated_at' => $hiringRequest->updated_at,
            'requested_user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'active_profile' => $user->active_profile,
                'profile_picture' => $user->profile_picture,
                'country' => $user->country,
                'state' => $user->state,
                'city' => $user->city,
                'region' => $user->region,
                'street_address' => $user->street_address,
                'zip_code' => $user->zip_code,
                'full_address' => $user->full_address,
                'profile' => $employer, // You may format this as needed too
            ],
            'assigned_job_seekers' => $hiringRequest->assignedJobSeekers->map(function ($js) {
                return [
                    'id' => $js->id,
                    'name' => $js->user->name ?? null,
                    'email' => $js->user->email ?? null,
                    'member_id' => $js->member_id,
                    'average_review_rating' => $js->average_review_rating,
                    'review_summary' => $js->review_summary,
                    'approved_job_roles' => $js->approved_job_category,
                    'approved_job_category' => $js->approved_job_category,
                    'pivot' => $js->pivot,
                    'applied_jobs' => $js->applied_jobs,
                    'user' => [
                        'id' => $js->user->id ?? null,
                        'name' => $js->user->name ?? null,
                        'email' => $js->user->email ?? null,
                        'active_profile' => $js->user->active_profile ?? null,
                        'profile_picture' => $js->user->profile_picture ?? null,
                        'country' => $js->user->country ?? null,
                        'state' => $js->user->state ?? null,
                        'city' => $js->user->city ?? null,
                        'region' => $js->user->region ?? null,
                        'street_address' => $js->user->street_address ?? null,
                        'zip_code' => $js->user->zip_code ?? null,
                        'full_address' => $js->user->full_address ?? null,
                    ]
                ];
            }),
            'released_job_seekers' => $hiringRequest->releasedJobSeekers->map(function ($js) {
                return [
                    'id' => $js->id,
                    'name' => $js->user->name ?? null,
                    'email' => $js->user->email ?? null,
                    'member_id' => $js->member_id,
                    'average_review_rating' => $js->average_review_rating,
                    'review_summary' => $js->review_summary,
                    'approved_job_roles' => $js->approved_job_category,
                    'approved_job_category' => $js->approved_job_category,
                    'pivot' => $js->pivot,
                    'applied_jobs' => $js->applied_jobs,
                    'user' => [
                        'id' => $js->user->id ?? null,
                        'name' => $js->user->name ?? null,
                        'email' => $js->user->email ?? null,
                        'active_profile' => $js->user->active_profile ?? null,
                        'profile_picture' => $js->user->profile_picture ?? null,
                        'country' => $js->user->country ?? null,
                        'state' => $js->user->state ?? null,
                        'city' => $js->user->city ?? null,
                        'region' => $js->user->region ?? null,
                        'street_address' => $js->user->street_address ?? null,
                        'zip_code' => $js->user->zip_code ?? null,
                        'full_address' => $js->user->full_address ?? null,
                    ]
                ];
            }),

    ]);
}



    // Assign JobSeekers to a HiringRequest
    public function assignJobSeekers(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'job_seekers' => 'required|array|min:1|max:100',
            'job_seekers.*.id' => 'required|distinct|exists:job_seekers,id',
            'job_seekers.*.hourly_rate' => 'required|numeric|min:0.01|max:100000',
            'job_seekers.*.total_hours' => 'required|integer|min:1|max:100000',
            'job_seekers.*.total_amount' => 'nullable|numeric|min:0|max:99999999',
            'job_seekers.*.job_application_id' => 'nullable|exists:applied_jobs,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $hiringRequest = HiringRequest::find($id);

        if (!$hiringRequest) {
            return response()->json(['message' => 'HiringRequest not found'], 404);
        }

        if (in_array($hiringRequest->status, ['completed', 'canceled', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => 'This hiring request is closed.'], 422);
        }

        // Validate applications + double-booking before writing (#25).
        foreach ($request->job_seekers as $entry) {
            if (!empty($entry['job_application_id'])) {
                $appliedJob = AppliedJob::find($entry['job_application_id']);
                if (!$appliedJob || (int) $appliedJob->job_seeker_id !== (int) $entry['id']) {
                    return response()->json(['success' => false, 'message' => 'Job application does not belong to the specified candidate.'], 422);
                }
            }
            $doubleBooked = DB::table('hiring_request_job_seeker')
                ->join('hiring_requests', 'hiring_requests.id', '=', 'hiring_request_job_seeker.hiring_request_id')
                ->where('hiring_request_job_seeker.job_seeker_id', $entry['id'])
                ->where('hiring_request_job_seeker.status', 'assigned')
                ->where('hiring_request_job_seeker.hiring_request_id', '!=', $hiringRequest->id)
                ->whereNotIn('hiring_requests.status', ['completed', 'canceled', 'cancelled'])
                ->exists();
            if ($doubleBooked) {
                return response()->json(['success' => false, 'message' => 'A candidate is already assigned to another active hiring request.'], 422);
            }
        }

        DB::transaction(function () use ($request, $hiringRequest) {
            $jobSeekerData = [];
            foreach ($request->job_seekers as $jobSeeker) {
                // Server-computed total — client total_amount is ignored.
                $jobSeekerData[$jobSeeker['id']] = [
                    'hourly_rate' => $jobSeeker['hourly_rate'],
                    'total_hours' => $jobSeeker['total_hours'],
                    'total_amount' => round((float) $jobSeeker['hourly_rate'] * (int) $jobSeeker['total_hours'], 2),
                    'status' => 'assigned',
                ];
                if (!empty($jobSeeker['job_application_id'])) {
                    AppliedJob::where('id', $jobSeeker['job_application_id'])
                        ->where('job_seeker_id', $jobSeeker['id'])
                        ->update(['status' => 'approved']);
                }
            }
            $hiringRequest->jobSeekers()->syncWithoutDetaching($jobSeekerData);
            if ($hiringRequest->status !== 'confirmed') {
                $hiringRequest->status = 'assigned';
            }
            $hiringRequest->save();
        });

        // Update PostJob status if it exists for this HiringRequest
        $postJob = PostJob::where('hiring_request_id', $hiringRequest->id)->first();
        if ($postJob) {
            $postJob->status = 'assigned';
            $postJob->save();
        }

        // Notify employer and assigned job seekers
        try {
            $frontendUrl = frontendUrl();
            $assignedNames = [];
            foreach ($request->job_seekers as $entry) {
                $seeker = JobSeeker::with('user')->find($entry['id']);
                if ($seeker && $seeker->user && $seeker->user->email) {
                    $assignedNames[] = $seeker->user->name ?: $seeker->user->email;
                    \Illuminate\Support\Facades\Mail::to($seeker->user->email)->send(new \App\Mail\MustafizNotificationMail(
                        'You have been assigned to Hiring Request #' . $hiringRequest->id,
                        'New Assignment Confirmed',
                        [
                            'Congratulations! You have been assigned to a hiring request through Mustafiz Foundation.',
                            'Please log in to your dashboard to review assignment details.',
                        ],
                        $seeker->user->name ?: 'there',
                        [
                            'Request ID' => '#' . $hiringRequest->id,
                            'Rate' => '$' . number_format((float) $entry['hourly_rate'], 2) . '/hr',
                            'Hours' => (string) $entry['total_hours'],
                            'Total' => '$' . number_format(round((float) $entry['hourly_rate'] * (int) $entry['total_hours'], 2), 2),
                        ],
                        'View Dashboard',
                        $frontendUrl . '/dashboard'
                    ));
                }
            }
            if ($hiringRequest->email && !empty($assignedNames)) {
                \Illuminate\Support\Facades\Mail::to($hiringRequest->email)->send(new \App\Mail\MustafizNotificationMail(
                    'Worker assigned to Hiring Request #' . $hiringRequest->id,
                    'Candidate Assigned',
                    [
                        'A candidate has been assigned to your hiring request #' . $hiringRequest->id . '.',
                    ],
                    $hiringRequest->name ?: 'there',
                    [
                        'Request ID' => '#' . $hiringRequest->id,
                        'Assigned Candidate(s)' => implode(', ', $assignedNames),
                        'Status' => 'Assigned',
                    ],
                    'View Candidates',
                    $frontendUrl . '/employer/candidates'
                ));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Assign worker mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'JobSeekers assigned and applications approved successfully!',
            'hiring_request' => $hiringRequest
        ]);
    }


    public function releaseJobSeeker(Request $request, $hiringRequestId, $jobSeekerId)
    {
        $hiringRequest = HiringRequest::find($hiringRequestId);

        if (!$hiringRequest) {
            return response()->json(['message' => 'HiringRequest not found'], 404);
        }

        // Check if the job seeker is attached to the hiring request
        if (!$hiringRequest->jobSeekers()->where('job_seeker_id', $jobSeekerId)->exists()) {
            return response()->json(['message' => 'JobSeeker not assigned to this HiringRequest'], 404);
        }

        // Update the pivot status to 'released'
        $hiringRequest->jobSeekers()->updateExistingPivot($jobSeekerId, ['status' => 'released']);

        // Check if there are still any assigned job seekers left for this hiring request
        $hasAssigned = $hiringRequest->jobSeekers()->wherePivot('status', 'assigned')->exists();

        if (!$hasAssigned) {
            // Revert HiringRequest and its PostJob back to pending/open when no assigned workers remain
            if ($hiringRequest->status === 'assigned') {
                $hiringRequest->status = 'pending';
                $hiringRequest->save();
            }

            $postJob = PostJob::where('hiring_request_id', $hiringRequest->id)->first();
            if ($postJob && $postJob->status === 'assigned') {
                $postJob->status = 'open';
                $postJob->save();
            }

            // Get the AppliedJob related to this post job and job seeker
            $appliedJob = AppliedJob::whereHas('postJob', function ($query) use ($hiringRequestId) {
                $query->where('hiring_request_id', $hiringRequestId);
            })->where('job_seeker_id', $jobSeekerId)->first();

            if ($appliedJob) {
                // applied_jobs.status enum is pending/approved/rejected —
                // 'released' violated the DB check constraint (500).
                $appliedJob->status = 'pending';
                $appliedJob->save();
            }
        }

        // Notify employer and released job seeker
        try {
            $frontendUrl = frontendUrl();
            $seeker = JobSeeker::with('user')->find($jobSeekerId);
            if ($seeker && $seeker->user && $seeker->user->email) {
                \Illuminate\Support\Facades\Mail::to($seeker->user->email)->send(new \App\Mail\MustafizNotificationMail(
                    'Assignment update: Hiring Request #' . $hiringRequest->id,
                    'Assignment Released',
                    [
                        'Your assignment on hiring request #' . $hiringRequest->id . ' has been released by the admin team.',
                        'You remain available for future opportunities on Mustafiz Foundation Job Portal.',
                    ],
                    $seeker->user->name ?: 'there',
                    [
                        'Request ID' => '#' . $hiringRequest->id,
                        'Status' => 'Released',
                    ],
                    'Browse Jobs',
                    $frontendUrl . '/jobs'
                ));
            }
            if ($hiringRequest->email) {
                \Illuminate\Support\Facades\Mail::to($hiringRequest->email)->send(new \App\Mail\MustafizNotificationMail(
                    'Worker released from Hiring Request #' . $hiringRequest->id,
                    'Candidate Released',
                    [
                        'A candidate assignment on hiring request #' . $hiringRequest->id . ' has been released.',
                        'Current request status: ' . ucfirst((string) $hiringRequest->status) . '.',
                    ],
                    $hiringRequest->name ?: 'there',
                    [
                        'Request ID' => '#' . $hiringRequest->id,
                        'Candidate' => $seeker?->user?->name ?: ('Seeker #' . $jobSeekerId),
                        'Request Status' => ucfirst((string) $hiringRequest->status),
                    ],
                    'View Candidates',
                    $frontendUrl . '/employer/candidates'
                ));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Release worker mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'JobSeeker status updated to released successfully.',
        ]);
    }








    // Update status and assign JobSeekers if status is 'assigned'
    public function updateStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:pending,assigned,confirmed,completed,canceled,cancelled',
            'job_seeker_ids' => 'required_if:status,assigned|array', // Only require job_seeker_ids if status is 'assigned'
            'job_seeker_ids.*' => 'exists:job_seekers,id', // Ensure all JobSeeker IDs exist
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $HiringRequest = HiringRequest::find($id);

        if (!$HiringRequest) {
            return response()->json(['message' => 'HiringRequest not found'], 404);
        }

        // DB enum is 'canceled' (one l); accept the other spelling as alias.
        $targetStatus = $request->status === 'cancelled' ? 'canceled' : $request->status;
        $transitions = [
            'pending' => ['assigned', 'confirmed', 'canceled', 'cancelled'],
            'assigned' => ['completed', 'canceled', 'cancelled', 'pending'],
            'confirmed' => ['assigned', 'completed', 'canceled', 'cancelled'],
            'completed' => [],
            'canceled' => [],
            'cancelled' => [],
        ];
        $current = $HiringRequest->status ?: 'pending';
        if ($targetStatus !== $current && !in_array($targetStatus, $transitions[$current] ?? [], true)) {
            return response()->json(['success' => false, 'message' => "Hiring request cannot move from {$current} to {$targetStatus}."], 422);
        }

        if ($targetStatus == 'assigned') {
            $ids = array_values(array_unique(array_map('intval', $request->job_seeker_ids ?? [])));
            // Same double-booking guard as assignJobSeekers — this path
            // previously bypassed it (and sync() wiped pivot rates/status).
            $doubleBooked = DB::table('hiring_request_job_seeker')
                ->join('hiring_requests', 'hiring_requests.id', '=', 'hiring_request_job_seeker.hiring_request_id')
                ->whereIn('hiring_request_job_seeker.job_seeker_id', $ids)
                ->where('hiring_request_job_seeker.status', 'assigned')
                ->where('hiring_request_job_seeker.hiring_request_id', '!=', $HiringRequest->id)
                ->whereNotIn('hiring_requests.status', ['completed', 'canceled'])
                ->exists();
            if ($doubleBooked) {
                return response()->json(['success' => false, 'message' => 'A candidate is already assigned to another active hiring request.'], 422);
            }
            $sync = [];
            foreach ($ids as $candidateId) {
                $existing = DB::table('hiring_request_job_seeker')
                    ->where('hiring_request_id', $HiringRequest->id)
                    ->where('job_seeker_id', $candidateId)->first();
                $sync[$candidateId] = [
                    'hourly_rate' => $existing->hourly_rate ?? 0,
                    'total_hours' => $existing->total_hours ?? 0,
                    'total_amount' => $existing->total_amount ?? 0,
                    'status' => 'assigned',
                ];
            }
            $HiringRequest->jobSeekers()->syncWithoutDetaching($sync);
        }

        // Update the status of the HiringRequest
        $HiringRequest->status = $targetStatus;
        $HiringRequest->save();

        // If status is 'completed', send an email for review
        if ($targetStatus == 'completed') {
            try {
                Mail::to($HiringRequest->email)->send(new ReviewRequestMail($HiringRequest));
                Log::info('Email sent successfully to: ' . $HiringRequest->email);
            } catch (\Exception $e) {
                Log::error('Failed to send email: ' . $e->getMessage());
            }
        }
        return response()->json(['message' => 'HiringRequest status updated successfully!', 'request_quote' => $HiringRequest]);
    }


    public function getAvailableJobSeekers(Request $request)
    {
        if (!$request->filled('hiring_request_id') && $request->filled('request_quote_id')) {
            $request->merge(['hiring_request_id' => $request->input('request_quote_id')]);
        }
        $request->validate([
            'hiring_request_id' => 'nullable|exists:hiring_requests,id',
            'request_quote_id' => 'nullable|exists:hiring_requests,id',
            'per_page' => 'nullable|integer|min:1',
        ]);

        $perPage = clampedPerPage($request->input('per_page'), 10);

        // Eager load user
        $query = JobSeeker::with('user');

        if ($request->filled('hiring_request_id')) {
            $HiringRequest = HiringRequest::findOrFail($request->hiring_request_id);

            $selectedCategories = is_string($HiringRequest->selected_categories)
                ? json_decode($HiringRequest->selected_categories, true)
                : $HiringRequest->selected_categories;

            $requestedCategoryNames = collect($selectedCategories)->pluck('name')->toArray();

            $assignedJobSeekerIds = \DB::table('hiring_request_job_seeker')
                ->join('hiring_requests', 'hiring_request_job_seeker.hiring_request_id', '=', 'hiring_requests.id')
                ->where('hiring_requests.status', '!=', 'completed')
                ->where('hiring_request_job_seeker.status', 'assigned') // <-- added this line
                ->pluck('job_seeker_id')
                ->toArray();

            $query->whereNotIn('id', $assignedJobSeekerIds ?: [0])
                ->whereHas('approvedJobCategories', function ($q) use ($requestedCategoryNames) {
                    $q->whereIn('category', $requestedCategoryNames);
                });
        } else {
            $query->whereHas('approvedJobCategories', function ($q) {
                $q->whereNotNull('category');
            });
        }
        $availableJobSeekers = $query->paginate($perPage);

        // Fallback: if strict approved-category matching returns no seekers, list unassigned seekers
        if ($availableJobSeekers->total() === 0) {
            $fallbackQuery = JobSeeker::with('user');
            if ($request->filled('hiring_request_id')) {
                $assignedIds = \DB::table('hiring_request_job_seeker')
                    ->join('hiring_requests', 'hiring_request_job_seeker.hiring_request_id', '=', 'hiring_requests.id')
                    ->where('hiring_requests.status', '!=', 'completed')
                    ->where('hiring_request_job_seeker.status', 'assigned')
                    ->pluck('job_seeker_id')
                    ->toArray();
                if (!empty($assignedIds)) {
                    $fallbackQuery->whereNotIn('id', $assignedIds);
                }
            }
            $availableJobSeekers = $fallbackQuery->paginate($perPage);
        }

        // Transform each JobSeeker to include all attributes (including appends)
        $availableJobSeekers->getCollection()->transform(function ($jobSeekerModel) {
            $original = $jobSeekerModel->toArray(); // includes appends
            $insertAfterKey = 'id';

            $result = [];
            foreach ($original as $key => $value) {
                $result[$key] = $value;

                if ($key === $insertAfterKey) {
                    $result['name'] = $jobSeekerModel->user->name ?? null;
                    $result['email'] = $jobSeekerModel->user->email ?? null;
                }
            }

            return $result;
        });



        return response()->json($availableJobSeekers);
    }






    public function confirmQuote(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'area' => 'nullable|string|max:255',
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:30',
            'how_did_you_hear' => 'nullable|string|max:255',
            'event_date' => 'nullable|date',
            'start_time' => 'nullable|string|max:50',
            'categories' => 'nullable|array|max:50',
            'categories.*.id' => 'nullable|integer',
            'categories.*.name' => 'nullable|string|max:255',
            'categories.*.count' => 'nullable|integer|min:0',
            'number_of_guests' => 'nullable|integer|min:0',
            'event_location' => 'nullable|string|max:255',
            'event_details' => 'nullable|string|max:5000',
            'type_of_hiring' => 'nullable|string|max:100',
            'budget' => 'required|numeric|min:1|max:10000000',
            'success_url' => 'nullable|url|max:2048',
            'cancel_url' => 'nullable|url|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $hiringRequest = HiringRequest::find($id);
        if (!$hiringRequest) {
            return response()->json(['success' => false, 'message' => 'HiringRequest not found'], 404);
        }
        if (in_array($hiringRequest->status, ['completed', 'canceled', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => 'This hiring request is closed.'], 422);
        }

        $secret = config('services.stripe.secret');
        if (!$secret) {
            // Check before mutating: previously the request was left
            // 'confirmed' (unpaid) when Stripe was unconfigured.
            return response()->json(['success' => false, 'message' => 'Payment is not configured.'], 503);
        }

        // Only fields actually sent are updated — no null overwrite (#26).
        // Status stays as-is until the webhook confirms payment; setting
        // 'confirmed' here marked unpaid quotes as confirmed.
        $data = array_filter($validator->validated(), fn ($v) => $v !== null);
        unset($data['success_url'], $data['cancel_url']);
        if (array_key_exists('categories', $data)) {
            $data['categories'] = $data['categories'];
        }
        $hiringRequest->update($data);
        Stripe::setApiKey($secret);

        $successUrl = safeReturnUrl($request->input('success_url'), '/payment/success');
        $cancelUrl = safeReturnUrl($request->input('cancel_url'), '/payment/cancel');

        try {
            $session = Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'usd',
                        'product_data' => ['name' => 'Hiring Request #' . $hiringRequest->id],
                        'unit_amount' => (int) round(((float) $hiringRequest->budget) * 100),
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'success_url' => $successUrl . (str_contains($successUrl, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $cancelUrl,
                'metadata' => [
                    'payable_type' => 'App\\Models\\HiringRequest',
                    'payable_id' => (string) $hiringRequest->id,
                    'user_id' => (string) $hiringRequest->user_id,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Confirm quote Stripe session failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Payment link could not be created.'], 502);
        }

        // Payment record so the webhook can reconcile (#26).
        \App\Models\Payment::create([
            'user_id' => $hiringRequest->user_id,
            'gateway' => 'stripe',
            'amount' => round((float) $hiringRequest->budget, 2),
            'currency' => 'USD',
            'status' => 'pending',
            'session_id' => $session->id,
            'payable_type' => 'App\\Models\\HiringRequest',
            'payable_id' => $hiringRequest->id,
        ]);

        try {
            Mail::to($hiringRequest->email)->send(new HiringRequestPaymentMail($hiringRequest, $session->url));
        } catch (\Throwable $e) {
            Log::warning('Confirm quote mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'HiringRequest confirmed successfully! A payment link has been sent to your email.',
            'request_quote' => $hiringRequest->fresh(),
            'payment_url' => $session->url,
        ]);
    }
}
