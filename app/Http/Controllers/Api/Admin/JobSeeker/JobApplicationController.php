<?php

namespace App\Http\Controllers\Api\Admin\JobSeeker;

use App\Http\Controllers\Controller;
use App\Models\AppliedJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;

class JobApplicationController extends Controller
{
    /**
     * Job applications of either kind; waiting-list entries have their own controller.
     */
    private function hiringRequestQuery()
    {
        return AppliedJob::whereIn('job_type', ['hiring_request_apply', 'regular_job_apply']);
    }

    /**
     * Get the list of job applications.
     */
    public function getJobApplications(Request $request)
    {
        $query = AppliedJob::with(['jobSeeker', 'admin', 'jobCategory', 'postJob']);

        // Filter by hiring_request_id via related postJob
        if ($request->has('hiring_request_id') && $request->hiring_request_id != '') {
            $hiringRequestId = $request->hiring_request_id;
            $query->whereHas('postJob', function ($q) use ($hiringRequestId) {
                $q->where('hiring_request_id', $hiringRequestId);
            });
        }


        // ✅ Filter by post_job_id
        if ($request->has('post_job_id') && $request->post_job_id != '') {
            $query->where('post_job_id', $request->post_job_id);
        }


        // Filter by category (array-based match)
        if ($request->has('category') && $request->category != '') {
            $query->where('category', $request->category);
        }

        // Filter by area (array-based match)
        if ($request->has('area') && $request->area != '') {
            $query->whereJsonContains('area', $request->area);
        }

        // Search functionality
        if ($request->has('search') && $request->search != '') {
            $searchTerm = $request->search;
            $query->where(function ($query) use ($searchTerm) {
                $query->where('name', 'like', '%' . escapeLike((string) $searchTerm) . '%')
                    ->orWhere('phone', 'like', '%' . escapeLike((string) $searchTerm) . '%')
                    ->orWhere('email', 'like', '%' . escapeLike((string) $searchTerm) . '%')
                    ->orWhere('country', 'like', '%' . escapeLike((string) $searchTerm) . '%')
                    ->orWhere('city', 'like', '%' . escapeLike((string) $searchTerm) . '%')
                    ->orWhere('address', 'like', '%' . escapeLike((string) $searchTerm) . '%');
            });
        }

        // Deep-test integration: job_type/status filters so the applied-job
        // list can exclude waiting-list entries (allowlisted values only).
        if (in_array($request->input('job_type'), ['waiting_list', 'hiring_request_apply', 'regular_job_apply'], true)) {
            $query->where('job_type', $request->input('job_type'));
        } else {
            $query->where('job_type', '!=', 'waiting_list');
        }
        if (in_array($request->input('status'), ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $request->input('status'));
        }

        $perPage = clampedPerPage($request->get('per_page'), 10);
        $jobApplications = $query->latest()->paginate($perPage);

        return response()->json($jobApplications, 200);
    }

    /**
     * Admin update job application details.
     */
    public function updateJobApplication(Request $request, $jobApplicationId)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:15',
            'email' => 'nullable|email|max:255',
            'date_of_birth' => 'nullable|date',
            'country' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'post_code' => 'nullable|string|max:10',
            'address' => 'nullable|string|max:255',
            'interest_file' => 'nullable|mimes:pdf,doc,docx,jpg,jpeg,png|max:5120',
            'area' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $appliedJob = $this->hiringRequestQuery()->findOrFail($jobApplicationId);

        $appliedJob->name = $request->name ?? $appliedJob->name;
        $appliedJob->phone = $request->phone ?? $appliedJob->phone;
        $appliedJob->email = $request->email ?? $appliedJob->email;
        $appliedJob->date_of_birth = $request->date_of_birth ?? $appliedJob->date_of_birth;
        $appliedJob->country = $request->country ?? $appliedJob->country;
        $appliedJob->city = $request->city ?? $appliedJob->city;
        $appliedJob->post_code = $request->post_code ?? $appliedJob->post_code;
        $appliedJob->address = $request->address ?? $appliedJob->address;
        $appliedJob->area = $request->area ?? $appliedJob->area;
        $appliedJob->category = $request->category ?? $appliedJob->category;

        if ($request->hasFile('interest_file')) {
            $appliedJob->interest_file = uploadFileToS3($request->file('interest_file'), 'interest_files/' . $appliedJob->job_seeker_id);
        }

        $appliedJob->save();

        return response()->json([
            'status' => true,
            'message' => 'Job application updated successfully!',
            'applied_job' => $appliedJob,
        ], 200);
    }

    /**
     * Admin update job application status.
     */
    public function adminUpdateJobApplication(Request $request, $jobApplicationId)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:pending,approved,rejected',
            'review_comments' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $appliedJob = $this->hiringRequestQuery()->with(['jobSeeker.user', 'postJob'])->findOrFail($jobApplicationId);

        $appliedJob->status = $request->status;
        $appliedJob->review_comments = $request->review_comments;
        $appliedJob->admin_id = Auth::guard('admin')->id();

        $appliedJob->save();

        // Send job application status update email
        try {
            $recipientEmail = $appliedJob->email ?: $appliedJob->jobSeeker?->user?->email;
            $recipientName = $appliedJob->name ?: $appliedJob->jobSeeker?->user?->name ?: 'there';
            if ($recipientEmail && in_array($request->status, ['approved', 'rejected'], true)) {
                $frontendUrl = rtrim(config('app.frontend_url'), '/');
                $jobTitle = $appliedJob->postJob?->title ?: ($appliedJob->category ?: 'Job Application');
                $isApproved = $request->status === 'approved';
                \Illuminate\Support\Facades\Mail::to($recipientEmail)->send(new \App\Mail\MustafizNotificationMail(
                    'Application update: ' . $jobTitle . ' (' . ucfirst($request->status) . ')',
                    $isApproved ? 'Job Application Approved' : 'Job Application Status Update',
                    [
                        $isApproved
                            ? 'Congratulations! Your application for ' . $jobTitle . ' has been approved.'
                            : 'Thank you for applying for ' . $jobTitle . '. After review, we are unable to move forward at this time.',
                        $request->review_comments ? ('Reviewer note: ' . $request->review_comments) : 'Log in to your dashboard to view your application status.',
                    ],
                    $recipientName,
                    [
                        'Position' => $jobTitle,
                        'Status' => ucfirst($request->status),
                    ],
                    'View My Applications',
                    $frontendUrl . '/dashboard'
                ));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Job application status mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'status' => true,
            'message' => 'Job application updated successfully!',
            'applied_job' => $appliedJob,
        ], 200);
    }

    /**
     * Get details of a specific job application.
     */
    public function getJobApplicationDetails($jobApplicationId)
    {
        $appliedJob = $this->hiringRequestQuery()
            ->with('jobSeeker', 'admin')
            ->findOrFail($jobApplicationId);

        return response()->json([
            'status' => true,
            'message' => 'Job application details retrieved successfully!',
            'applied_job' => $appliedJob,
        ], 200);
    }

    /**
     * Delete a job application (admin only).
     */
    public function deleteJobApplication($jobApplicationId)
    {
        $appliedJob = $this->hiringRequestQuery()->findOrFail($jobApplicationId);

        $appliedJob->delete();

        return response()->json([
            'status' => true,
            'message' => 'Job application deleted successfully!',
        ], 200);
    }
}
