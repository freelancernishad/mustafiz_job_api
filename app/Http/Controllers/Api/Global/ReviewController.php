<?php

namespace App\Http\Controllers\Api\Global;

use App\Models\Review;
use App\Models\JobSeeker;
use App\Models\HiringRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Reviews (#8): authenticated employer only, and only for their own
 * hiring request with the candidate actually assigned. Reviewer identity
 * always comes from the token, never from the request/hiring-request row.
 */
class ReviewController extends Controller
{
    private function ownedHiringRequest($id): ?HiringRequest
    {
        return HiringRequest::with('jobSeekers')
            ->where('id', $id)
            ->where('user_id', Auth::guard('user')->id())
            ->first();
    }

    private function createReview($reviewer, HiringRequest $hiringRequest, int $jobSeekerId, array $data): ?Review
    {
        $exists = Review::where('reviewer_id', $reviewer->id)
            ->where('job_seeker_id', $jobSeekerId)
            ->where('request_quote_id', $hiringRequest->id)
            ->exists();
        if ($exists) {
            return null;
        }

        return Review::create([
            'job_seeker_id' => $jobSeekerId,
            'applied_job_id' => null,
            'reviewer_id' => $reviewer->id,
            'reviewer_name' => $reviewer->name,
            'reviewer_email' => $reviewer->email,
            'reviewer_phone' => $reviewer->phone_number,
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
            'title' => $data['title'] ?? 'Review',
            'reviewer_type' => 'employer',
            'request_quote_id' => $hiringRequest->id,
        ]);
    }

    public function addReviewsForHiringRequest(Request $request, $HiringRequestId)
    {
        $validator = Validator::make($request->all(), [
            'reviews' => 'required|array|min:1|max:50',
            'reviews.*.job_seeker_id' => 'required|integer|exists:job_seekers,id',
            'reviews.*.rating' => 'required|integer|min:1|max:5',
            'reviews.*.comment' => 'nullable|string|max:2000',
            'reviews.*.title' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $hiringRequest = $this->ownedHiringRequest($HiringRequestId);
        if (!$hiringRequest) {
            return response()->json(['success' => false, 'message' => 'Hiring request not found.'], 404);
        }

        if ($hiringRequest->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Reviews can be submitted after the hiring request is completed.'], 422);
        }
        $reviewer = Auth::guard('user')->user();
        $assignedIds = $hiringRequest->jobSeekers
            ->filter(fn ($js) => ($js->pivot->status ?? 'assigned') === 'assigned')
            ->pluck('id')->all();

        // Validate everything before writing anything (atomic batch).
        foreach ($request->reviews as $reviewData) {
            if (!in_array((int) $reviewData['job_seeker_id'], $assignedIds, true)) {
                return response()->json(['success' => false, 'message' => 'A specified JobSeeker is not assigned to this HiringRequest.'], 422);
            }
        }

        $created = DB::transaction(function () use ($request, $reviewer, $hiringRequest) {
            $count = 0;
            foreach ($request->reviews as $reviewData) {
                if ($this->createReview($reviewer, $hiringRequest, (int) $reviewData['job_seeker_id'], $reviewData)) {
                    $count++;
                }
            }
            return $count;
        });

        if ($created === 0) {
            return response()->json(['success' => false, 'message' => 'These reviews have already been submitted.'], 409);
        }

        return response()->json(['success' => true, 'message' => 'Reviews added successfully.', 'created' => $created], 201);
    }

    public function addReviewForJobSeeker(Request $request, $jobSeekerId)
    {
        $validator = Validator::make($request->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
            'title' => 'nullable|string|max:255',
            'request_quote_id' => 'required|integer|exists:hiring_requests,id',
            'hiring_request_id' => 'nullable|integer|exists:hiring_requests,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $jobSeeker = JobSeeker::find($jobSeekerId);
        if (!$jobSeeker) {
            return response()->json(['success' => false, 'message' => 'JobSeeker not found.'], 404);
        }

        $hiringRequest = $this->ownedHiringRequest($request->input('hiring_request_id') ?? $request->request_quote_id);
        if (!$hiringRequest) {
            return response()->json(['success' => false, 'message' => 'Hiring request not found.'], 404);
        }
        if ($hiringRequest->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Reviews can be submitted after the hiring request is completed.'], 422);
        }
        $assigned = $hiringRequest->jobSeekers->firstWhere('id', $jobSeeker->id);
        if (!$assigned || ($assigned->pivot->status ?? 'assigned') !== 'assigned') {
            return response()->json(['success' => false, 'message' => 'The JobSeeker is not assigned to this HiringRequest.'], 422);
        }

        $review = $this->createReview(Auth::guard('user')->user(), $hiringRequest, $jobSeeker->id, $validator->validated());
        if (!$review) {
            return response()->json(['success' => false, 'message' => 'This review has already been submitted.'], 409);
        }

        return response()->json(['success' => true, 'message' => 'Review added successfully.', 'data' => $review], 201);
    }

    /** Reviews received by the authenticated job seeker (#56). */
    public function getMyReviews(Request $request)
    {
        $user = Auth::guard('user')->user() ?? Auth::guard('api')->user();
        if (!$user) {
            return response()->json(['success' => false, 'status' => false, 'message' => 'Unauthorized'], 401);
        }
        if ($user->active_profile !== 'JobSeeker' || !$user->jobSeeker) {
            return response()->json([
                'success' => false,
                'status' => false,
                'message' => 'You must have an active JobSeeker profile to access this.',
            ], 403);
        }

        $reviews = $user->jobSeeker->reviews()->latest()
            ->paginate(clampedPerPage($request->query('per_page'), 10));
        // The reviewer's contact details are not for the reviewed person.
        $reviews->getCollection()->makeHidden(['reviewer_email', 'reviewer_phone', 'reviewer_id']);

        return response()->json([
            'success' => true,
            'status' => true,
            'message' => 'Reviews fetched successfully',
            'data' => $reviews,
        ], 200);
    }
}
