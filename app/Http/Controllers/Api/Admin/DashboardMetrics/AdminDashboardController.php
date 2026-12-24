<?php

namespace App\Http\Controllers\Api\Admin\DashboardMetrics;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Package;
use App\Models\Payment;
use App\Models\UserPackage;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;

class AdminDashboardController extends Controller
{
    /**
     * Display the dashboard metrics.
     *
     * @return JsonResponse
     */


     public function index(Request $request)
     {
         $request->validate([
             'year' => 'nullable|integer|min:2000|max:2100',
             'week' => 'nullable|in:current,last',
             'from_date' => 'nullable|date',
             'to_date' => 'nullable|date',
         ]);
         $year = $request->year ?? now()->year;
         $week = $request->week ?? 'current';

         $fromDate = $request->from_date;


         $toDate = isset($request->to_date) ? $request->to_date : $fromDate;





         // Total users
         $totalUsers = User::count();

         // New registrations in the last 7 days
         $newRegistrations = User::where('created_at', '>=', now()->subDays(7))->count();

         // Subscribed users
         $subscribedUserCount = UserPackage::where('started_at', '<=', Carbon::now())
            ->where('ends_at', '>=', Carbon::now())
            ->where('status', 'active')
            ->distinct()
            ->count('user_id');

         // Pending verifications
         $pendingVerifications = User::whereNull('email_verified_at')->count();

         // Package revenue data (monthly, yearly, weekly)
         $packageRevenueData = getPackageRevenueData($year, $week);

         // Total revenue by package
         $totalRevenueByPackage = $packageRevenueData['total_revenue_per_package'];

         // Weekly package revenue max value
         $weeklyPackageRevenueMax = $packageRevenueData['weekly_package_revenue_max'];

         // Calculate revenue by package within a date range if provided
         $revenueByDate = [];
         if ($fromDate) {
             $revenueByDate = Package::all()->map(function ($package) use ($fromDate, $toDate) {
                 // Query to get total revenue for the package within the specified date range or day
                 $totalAmountQuery = Payment::whereIn('payable_type', ['App\\Models\\Package', 'Package'])
                     ->where('payable_id', $package->id)
                     ->completed(); // Use the 'completed' scope to filter by completed payments

                 // Check if 'toDate' is undefined and apply appropriate date filter
                 $totalAmountQuery->whereBetween('paid_at', [
                     Carbon::parse($fromDate)->startOfDay(),
                     Carbon::parse($toDate ?: $fromDate)->endOfDay(),
                 ]);

                 // Sum the total amount
                 $totalAmount = $totalAmountQuery->sum('amount');

                 return [
                     'name' => $package->name,
                     'package_name' => $package->name,
                     'total_amount' => round((float) $totalAmount, 2),
                 ];
             })->toArray();
         }


        // Calculate total revenue across all packages
        $totalRevenue = Payment::whereIn('payable_type', ['App\\Models\\Package', 'Package'])
            ->completed()  // Use the 'completed' scope for completed payments
            ->sum('amount');


         return response()->json([
             'total_users' => $totalUsers,
             'new_registrations' => $newRegistrations,
             'subscribed_users' => $subscribedUserCount,
             'pending_verifications' => $pendingVerifications,
             'package_revenue' => $packageRevenueData['monthly_package_revenue'],
             'package_revenue_max' => $packageRevenueData['monthly_package_revenue_max'],
             'total_revenue_per_package' => $totalRevenueByPackage,
             'yearly_package_revenue' => $packageRevenueData['yearly_package_revenue'],
             'weekly_package_revenue' => $packageRevenueData['weekly_package_revenue'],
             'weekly_package_revenue_max' => $weeklyPackageRevenueMax,
             'revenue_by_date' => $revenueByDate, // Revenue by package within date range
             'total_revenue' => round((float) $totalRevenue, 2),
         ]);
     }


}
