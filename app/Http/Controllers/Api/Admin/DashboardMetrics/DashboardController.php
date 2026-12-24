<?php

namespace App\Http\Controllers\Api\Admin\DashboardMetrics;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\JobSeeker;
use App\Models\Employer;
use App\Models\AppliedJob;
use App\Models\HiringRequest;
use App\Models\JobCategory;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function getOverview()
    {
        // Total counts
        $totalJobSeekers = JobSeeker::count();
        $totalEmployers = Employer::count();
        $totalJobApplications = AppliedJob::where('job_type', '!=', 'waiting_list')->count();
        $totalWaitingRequests = AppliedJob::where('job_type', 'waiting_list')->count();
        $totalHiringRequests = HiringRequest::count();
        $parentCategoryIds = JobCategory::whereNull('parent_id')->pluck('id');
        $totalJobCategories = JobCategory::where(function ($q) use ($parentCategoryIds) {
            $q->whereNull('parent_id')->orWhereIn('parent_id', $parentCategoryIds);
        })->count();

        // Recent activity counts (last 7 days)
        $recentJobSeekers = JobSeeker::where('created_at', '>=', Carbon::now()->subDays(7))->count();
        $recentJobApplications = AppliedJob::where('job_type', '!=', 'waiting_list')->where('created_at', '>=', Carbon::now()->subDays(7))->count();
        $recentWaitingRequests = AppliedJob::where('job_type', 'waiting_list')->where('created_at', '>=', Carbon::now()->subDays(7))->count();
        $recentHiringRequests = HiringRequest::where('created_at', '>=', Carbon::now()->subDays(7))->count();

        // Status breakdowns (separate waiting_list vs all job applications)
        $waitingStatusesRaw = AppliedJob::where('job_type', 'waiting_list')
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->get()
            ->pluck('count', 'status');

        $waitingStatuses = [
            'pending' => $waitingStatusesRaw->get('pending', 0),
            'approved' => $waitingStatusesRaw->get('approved', 0),
            'rejected' => $waitingStatusesRaw->get('rejected', 0),
        ];

        $jobApplicationStatusesRaw = AppliedJob::where('job_type', '!=', 'waiting_list')->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->get()
            ->pluck('count', 'status');

        $jobApplicationStatuses = [
            'pending' => $jobApplicationStatusesRaw->get('pending', 0),
            'approved' => $jobApplicationStatusesRaw->get('approved', 0),
            'rejected' => $jobApplicationStatusesRaw->get('rejected', 0),
        ];

        $HiringRequestStatusesRaw = HiringRequest::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->get()
            ->pluck('count', 'status');

        $HiringRequestStatuses = [
            'pending'    => $HiringRequestStatusesRaw->get('pending', 0),
            'confirmed'  => $HiringRequestStatusesRaw->get('confirmed', 0),
            'assigned'   => $HiringRequestStatusesRaw->get('assigned', 0),
            'completed'  => $HiringRequestStatusesRaw->get('completed', 0),
            'canceled'   => $HiringRequestStatusesRaw->get('canceled', 0),
        ];

        return response()->json([
            'total_counts' => [
                'job_seekers' => $totalJobSeekers,
                'employers' => $totalEmployers,
                'job_applications' => $totalJobApplications,
                'waiting_requests' => $totalWaitingRequests,
                'hiring_requests' => $totalHiringRequests,
                'job_categories' => $totalJobCategories,
            ],
            'recent_activity' => [
                'job_seekers' => $recentJobSeekers,
                'job_applications' => $recentJobApplications,
                'waiting_requests' => $recentWaitingRequests,
                'hiring_requests' => $recentHiringRequests,
                'time_period' => 'last_7_days',
            ],
            'status_breakdowns' => [
                'waiting_requests' => $waitingStatuses,
                'job_applications' => $jobApplicationStatuses,
                'hiring_requests' => $HiringRequestStatuses,
            ]
        ]);
    }

    public function getStatistics()
    {
        // Monthly trends for the past 6 months
        $months = [];
        $jobSeekerData = [];
        $jobApplicationData = [];
        $HiringRequestData = [];

        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->subMonths($i);
            $month = $date->format('M Y');
            $months[] = $month;

            $start = $date->copy()->startOfMonth();
            $end = $date->copy()->endOfMonth();

            $jobSeekerData[] = JobSeeker::whereBetween('created_at', [$start, $end])->count();
            $jobApplicationData[] = AppliedJob::where('job_type', '!=', 'waiting_list')->whereBetween('created_at', [$start, $end])->count();
            $HiringRequestData[] = HiringRequest::whereBetween('created_at', [$start, $end])->count();
        }

// Top job categories by applications
$topCategories = JobCategory::select([
    'job_categories.id',
    'job_categories.name',
    \DB::raw('COUNT(applied_jobs.id) as applications_count')
])
->leftJoin('applied_jobs', 'job_categories.id', '=', 'applied_jobs.job_category_id')
->groupBy('job_categories.id', 'job_categories.name') // Include all non-aggregated columns
->orderBy('applications_count', 'desc')
->limit(5)
->get()
->map(function($category) {
    return [
        'id' => $category->id,
        'name' => $category->name,
        'applications_count' => $category->applications_count
    ];
});

        // Get job seekers assigned to active HiringRequests (status != 'completed')
        $assignedJobSeekerIds = \DB::table('hiring_request_job_seeker')
            ->join('hiring_requests', 'hiring_request_job_seeker.hiring_request_id', '=', 'hiring_requests.id')
            ->whereNotIn('hiring_requests.status', ['completed', 'canceled', 'cancelled'])
            ->where('hiring_request_job_seeker.status', 'assigned')
            ->pluck('job_seeker_id')
            ->toArray();


        // Total job seekers count
        $totalJobSeekers = JobSeeker::count();

        // Available job seekers (not assigned to active requests)
        $availableJobSeekers = $totalJobSeekers - count(array_unique($assignedJobSeekerIds));

        // Active request quotes count
        $activeHiringRequestsCount = HiringRequest::whereNotIn('status', ['completed', 'canceled', 'cancelled'])->count();

        return response()->json([
            'monthly_trends' => [
                'months' => $months,
                'job_seekers' => $jobSeekerData,
                'job_applications' => $jobApplicationData,
                'hiring_requests' => $HiringRequestData,
            ],
            'top_categories' => $topCategories,
            'job_seeker_availability' => [
                'available' => $availableJobSeekers,
                'assigned_to_active_requests' => count(array_unique($assignedJobSeekerIds)),
                'total' => $totalJobSeekers,
            ],
            'active_hiring_requests' => $activeHiringRequestsCount,
            'metrics' => [
                'average_seekers_per_active_request' => $activeHiringRequestsCount > 0
                    ? count($assignedJobSeekerIds) / $activeHiringRequestsCount
                    : 0,
            ]
        ]);
    }

    public function getRecentActivities()
    {
        // Recent job applications
        $recentApplications = AppliedJob::with(['jobSeeker.user', 'jobCategory'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function($application) {
                return [
                    'id' => $application->id,
                    'job_seeker' => $application->jobSeeker?->user?->name,
                    'category' => $application->jobCategory?->name ?? $application->category,
                    'status' => $application->status,
                    'date' => $application->created_at?->format('M d, Y H:i'),
                ];
            });

        // Recent request quotes
        $recentQuotes = HiringRequest::orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function($quote) {
                return [
                    'id' => $quote->id,
                    'title' => $quote->title,
                    'status' => $quote->status,
                    'date' => $quote->created_at?->format('M d, Y H:i'),
                ];
            });

        // Recent job seekers
        $recentSeekers = JobSeeker::with('user')->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function($seeker) {
                return [
                    'id' => $seeker->id,
                    'name' => $seeker->user?->name,
                    'email' => $seeker->user?->email,
                    'date' => $seeker->created_at?->format('M d, Y H:i'),
                ];
            });

        return response()->json([
            'recent_applications' => $recentApplications,
            'recent_quotes' => $recentQuotes,
            'recent_seekers' => $recentSeekers,
        ]);
    }
}
