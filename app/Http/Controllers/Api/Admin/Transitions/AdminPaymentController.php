<?php

namespace App\Http\Controllers\Api\Admin\Transitions;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Http\Request;

class AdminPaymentController extends Controller
{
    /**
     * Get all types of transaction history.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAllTransactionHistory(Request $request)
    {
        // Initialize query
        $query = Payment::query()->with('user:id,name,email');

        // Filter by status if provided
        if ($request->filled('status') && in_array($request->input('status'), ['pending', 'completed', 'failed', 'canceled', 'cancelled', 'refunded'], true)) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = '%' . escapeLike((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('transaction_id', 'like', $term)
                  ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('email', 'like', $term));
            });
        }

        // Filter by gateway if provided
        if ($request->has('gateway')) {
            $query->where('gateway', $request->input('gateway'));
        }

        // Filter by specific payable type and ID
        if ($request->filled('payable_type')) {
            $map = [
                'Package' => ['App\\Models\\Package', 'Package'],
                'Invoice' => ['App\\Models\\Invoice', 'Invoice'],
                'HiringRequest' => ['App\\Models\\HiringRequest', 'HiringRequest'],
            ];
            $types = $map[$request->input('payable_type')] ?? null;
            if ($types) {
                $query->whereIn('payable_type', $types);
            }
            if ($request->filled('payable_id')) {
                $query->where('payable_id', $request->input('payable_id'));
            }
        }

        // Filter by coupon usage
        if ($request->has('coupon_id')) {
            $query->where('coupon_id', $request->input('coupon_id'));
        }

        // Filter by user if provided
        if ($request->has('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        // Apply date range filter based on `created_at`
        if ($request->has('start_date') && $request->has('end_date')) {
            $query->whereBetween('created_at', [
                $request->input('start_date'),
                $request->input('end_date'),
            ]);
        }

        // Apply date range filter based on `paid_at`
        if ($request->has('paid_start_date') && $request->has('paid_end_date')) {
            $query->whereBetween('paid_at', [
                $request->input('paid_start_date'),
                $request->input('paid_end_date'),
            ]);
        }

        // Fetch results with pagination and order by `paid_at` descending
        $transactions = $query->orderBy('paid_at', 'desc')->paginate(clampedPerPage($request->input('per_page'), 15));

        return response()->json($transactions);
    }
}
