<?php

use Carbon\Carbon;
use App\Models\Package;
use App\Models\Payment;

/**
 * Package revenue metrics (#34/#40).
 *
 * Payments store payable_type as the morph class (App\Models\Package);
 * older rows may hold the short name 'Package', so both are counted.
 * Aggregation is done in PHP over a bounded query so it works on both
 * MySQL and SQLite (no MONTH()/DAYOFWEEK()).
 */
function getPackageRevenueData($year = null, $week = 'current')
{
    $year = (int) ($year ?? now()->year);

    if ($week === 'last') {
        $weekStart = Carbon::now()->subWeek()->startOfWeek();
        $weekEnd = Carbon::now()->subWeek()->endOfWeek();
    } else {
        $weekStart = Carbon::now()->startOfWeek();
        $weekEnd = Carbon::now()->endOfWeek();
    }

    $packages = Package::all();
    $packageIds = $packages->pluck('id')->all();

    $monthlyResult = [];
    $totalRevenueByPackage = [];
    $totalRevenueByPackageYearly = [];
    $totalRevenueByPackageWeekly = [];

    $yearPayments = $packageIds
        ? Payment::whereIn('payable_type', ['App\\Models\\Package', 'Package'])
            ->whereIn('payable_id', $packageIds)
            ->completed()
            ->whereNotNull('paid_at')
            ->whereYear('paid_at', $year)
            ->get(['payable_id', 'amount', 'paid_at'])
        : collect();

    $weekPayments = $packageIds
        ? Payment::whereIn('payable_type', ['App\\Models\\Package', 'Package'])
            ->whereIn('payable_id', $packageIds)
            ->completed()
            ->whereBetween('paid_at', [$weekStart, $weekEnd])
            ->get(['payable_id', 'amount', 'paid_at'])
        : collect();

    foreach ($packages as $package) {
        $monthlyData = array_fill(0, 12, 0);
        foreach ($yearPayments->where('payable_id', $package->id) as $payment) {
            $month = Carbon::parse($payment->paid_at)->month;
            $monthlyData[$month - 1] += (float) $payment->amount;
        }
        $monthlyData = array_map(fn ($v) => round($v, 2), $monthlyData);
        $totalRevenue = array_sum($monthlyData);

        $monthlyResult[] = ['name' => $package->name, 'package_name' => $package->name, 'data' => $monthlyData];
        $totalRevenueByPackage[] = ['name' => $package->name, 'package_name' => $package->name, 'total_revenue' => $totalRevenue];
        $totalRevenueByPackageYearly[] = ['name' => $package->name, 'package_name' => $package->name, 'total_revenue_yearly' => $totalRevenue];

        $weeklyData = array_fill(0, 7, 0);
        foreach ($weekPayments->where('payable_id', $package->id) as $payment) {
            // dayOfWeek: 0 = Sunday .. 6 = Saturday (matches DAYOFWEEK-1)
            $weeklyData[Carbon::parse($payment->paid_at)->dayOfWeek] += (float) $payment->amount;
        }
        $weeklyData = array_map(fn ($v) => round($v, 2), $weeklyData);
        $totalRevenueByPackageWeekly[] = ['name' => $package->name, 'package_name' => $package->name, 'data' => $weeklyData];
    }

    $maxMonthlyRevenue = $totalRevenueByPackage
        ? max(array_column($totalRevenueByPackage, 'total_revenue'))
        : 0;

    $maxWeeklyRevenue = 0;
    foreach ($totalRevenueByPackageWeekly as $weeklyRevenue) {
        $maxWeeklyRevenue = max($maxWeeklyRevenue, max($weeklyRevenue['data']));
    }

    return [
        'monthly_package_revenue' => $monthlyResult,
        'monthly_package_revenue_max' => getDynamicMaxValue($maxMonthlyRevenue),
        'total_revenue_per_package' => $totalRevenueByPackage,
        'yearly_package_revenue' => $totalRevenueByPackageYearly,
        'weekly_package_revenue' => $totalRevenueByPackageWeekly,
        'weekly_package_revenue_max' => getDynamicMaxValue($maxWeeklyRevenue),
    ];
}

function getDynamicMaxValue($value)
{
    if ($value <= 0) {
        return 0;
    }
    $digitCount = strlen((string) (int) $value);
    $baseScale = 10 ** ($digitCount - 1);
    if ($digitCount < 3) {
        $baseScale = 100;
    }
    $maxValue = ceil($value / $baseScale) * $baseScale;
    if ($maxValue < $value) {
        $maxValue += $baseScale;
    }
    return $maxValue;
}
