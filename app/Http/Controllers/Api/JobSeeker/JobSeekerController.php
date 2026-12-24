<?php

namespace App\Http\Controllers\Api\JobSeeker;

use App\Models\JobSeeker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class JobSeekerController extends Controller
{


    /**
     * Get Authenticated Job Seeker Profile
     */
    public function getProfile(Request $request, $id = null)
    {
        if (isAdminRequest($request)) {
            // Admin is authenticated, fetch JobSeeker by ID
            $jobSeeker = JobSeeker::with([
            'HiringRequests' => function ($query) {
                // $query->whereIn('status', ['assigned', 'completed']); 
            },
            'user',
            'waitingLists',
            'jobApplications.postJob'
            ])->findOrFail($id);
        } else {
            // Otherwise, authenticate as JobSeeker
            $jobSeeker = Auth::guard('job_seeker')->user();
            if (!$jobSeeker) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 401);
            }

            // Retrieve the JobSeeker model with the required relations
            $jobSeeker = JobSeeker::with([
            'HiringRequests' => function ($query) {
                $query->whereIn('status', ['assigned', 'completed']); // Fetch both assigned and completed quotes
            },
            'user',
            'waitingLists',
            'jobApplications.postJob'
            ])->findOrFail($jobSeeker->id);
        }

        // return response()->json($jobSeeker->user);
        return response()->json([
            'id' => $jobSeeker->id,
            'name' => $jobSeeker->user->name,
            'profile_picture' => $jobSeeker->user->profile_picture,
            'member_id' => $jobSeeker->member_id,
            'id_no' => $jobSeeker->id_no,
            'phone_number' => $jobSeeker->phone_number,
            'email' => $jobSeeker->email,
            'email_verified' => (bool) $jobSeeker->user?->email_verified_at,
            'location' => $jobSeeker->location,
            'post_code' => $jobSeeker->post_code,
            'city' => $jobSeeker->city,
            'country' => $jobSeeker->country,
            'join_date' => $jobSeeker->join_date,
            'resume' => $jobSeeker->resume,

            'description' => $jobSeeker->description,
            'language' => $jobSeeker->language,
            'skills' => $jobSeeker->skills,
            'certificate' => $jobSeeker->certificate,
            'education' => $jobSeeker->education,
            'employment_history' => $jobSeeker->employment_history,
            'on_call_status' => $jobSeeker->on_call_status,



            'created_at' => $jobSeeker->created_at,
            'updated_at' => $jobSeeker->updated_at,
            'average_review_rating' => $jobSeeker->average_review_rating,
            'review_summary' => $jobSeeker->review_summary,
            'total_reviews' => $jobSeeker->total_reviews,
            'approved_job_roles' => $jobSeeker->approved_job_roles,
            'last_review' => $jobSeeker->last_review,
            'applied_jobs' => $jobSeeker->applied_jobs,
            'user' => $jobSeeker->user,
            'waiting_lists' => $jobSeeker->waitingLists,
            'job_applications' => $jobSeeker->jobApplications,
            'is_assigned_quote' => $jobSeeker->HiringRequests->where('status', 'assigned')->isNotEmpty(),
            'assigned_quotes' => $jobSeeker->HiringRequests->where('status', 'assigned')->values(),
            'completed_quotes' => $jobSeeker->HiringRequests->where('status', 'completed')->values(),
        ]);
    }






       /**
     * Update the full profile of the job seeker.
     */
    public function updateProfile(Request $request)
    {
        if (Auth::guard('job_seeker')->check()) {
            $jobSeeker = Auth::guard('job_seeker')->user();
        } elseif (isAdminRequest($request) && $request->has('job_seeker_id')) {
            $jobSeeker = JobSeeker::findOrFail($request->job_seeker_id);
        } else {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|unique:job_seekers,email,' . $jobSeeker->id,
            'phone_number' => 'nullable|string|max:15',
            'location' => 'nullable|string|max:255',
            'post_code' => 'nullable|string|max:10',
            'city' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'join_date' => 'nullable|date',
            'password' => 'nullable|string|min:6|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }

        $jobSeeker->fill($request->only([
            'name', 'email', 'phone_number', 'location', 'post_code', 'city', 'country', 'join_date'
        ]));

        if ($request->filled('password')) {
            $jobSeeker->password = Hash::make($request->password);
        }

        $jobSeeker->save();

        return response()->json(['message' => 'Profile updated successfully'], 200);
    }



    /**
     * Update Job Seeker Resume
     */
    public function updateResume(Request $request)
    {
        if ((Auth::guard('user')->check() || Auth::guard('api')->check())) {
            $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
            $jobSeeker = $user->jobSeeker;

            if (!$jobSeeker) {
                return response()->json([
                    'status' => false,
                    'message' => 'JobSeeker profile not found for user.',
                ], 404);
            }
            // Check if the user's active profile is JobSeeker
            if ($user->active_profile !== 'JobSeeker') {
                return response()->json([
                    'status' => false,
                    'message' => 'You must have an active JobSeeker profile to access this.',
                ], 403);
            }



        } elseif (isAdminRequest($request) && $request->has('job_seeker_id')) {
            $jobSeeker = JobSeeker::findOrFail($request->job_seeker_id);

        } else {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Validate resume (PDF/DOC/DOCX/image, max 5MB)
        $validator = Validator::make($request->all(), [
            'resume' => 'required|file|mimes:pdf,doc,docx,jpeg,png,jpg|max:5120',
        ], [
            'resume.mimes' => 'Resume must be a PDF, DOC, DOCX, JPG, or PNG file.',
            'resume.max' => 'Resume file size must not exceed 5 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // Save the resume
        $filePath = $jobSeeker->saveResume($request->file('resume'));

        // Update JobSeeker model
        $jobSeeker->resume = $filePath;
        $jobSeeker->save();

        return response()->json([
            'status' => true,
            'message' => 'Resume updated successfully!',
            'resume' => $filePath
        ]);
    }


    public function downloadResume(Request $request)
    {
        $jobSeeker = null;
        $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
        if ($user) {
            if ($user->active_profile !== 'JobSeeker' || !$user->jobSeeker) {
                return response()->json(['success' => false, 'status' => false, 'message' => 'JobSeeker profile not found.'], 404);
            }
            $jobSeeker = $user->jobSeeker;
        } elseif (isAdminRequest($request) && $request->filled('job_seeker_id')) {
            $jobSeeker = JobSeeker::find($request->job_seeker_id);
        }

        if (!$jobSeeker || empty($jobSeeker->resume)) {
            return response()->json(['success' => false, 'status' => false, 'message' => 'Resume not found.'], 404);
        }

        // Stored value may be a full S3 URL or a storage path; download
        // through the disk either way (#18).
        $path = (string) $jobSeeker->getRawOriginal('resume');
        $base = config('filesystems.disks.s3.url') ?: config('filesystems.disks.s3.file_load_base');
        if ($base && str_starts_with($path, rtrim($base, '/') . '/')) {
            $path = substr($path, strlen(rtrim($base, '/')) + 1);
        } elseif (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = ltrim((string) parse_url($path, PHP_URL_PATH), '/');
            $bucket = config('filesystems.disks.s3.bucket');
            if ($bucket && str_starts_with($path, $bucket . '/')) {
                $path = substr($path, strlen($bucket) + 1);
            }
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'pdf';
        if (!\Illuminate\Support\Facades\Storage::disk('s3')->exists($path)) {
            return response()->json(['success' => false, 'status' => false, 'message' => 'Resume file not found.'], 404);
        }

        return \Illuminate\Support\Facades\Storage::disk('s3')
            ->download($path, 'resume.' . $extension);
    }
}
