<?php

namespace App\Http\Controllers\Api\Global;

use Stripe\Stripe;
use App\Models\Payment;
use App\Models\UserPackage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Controller;

/**
 * Subscription management — authenticated owner only (#5). The webhook
 * recall / invoice-by-customer debug endpoints were removed entirely.
 */
class StripeSubscriptionController extends Controller
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    private function ownedPackage($userPackageId): ?UserPackage
    {
        return UserPackage::where('id', $userPackageId)
            ->where('user_id', Auth::guard('user')->id())
            ->first();
    }

    private function notFound()
    {
        return response()->json(['success' => false, 'message' => 'Subscription not found.'], 404);
    }

    public function checkSubscriptionStatus($userPackageId)
    {
        $userPackage = $this->ownedPackage($userPackageId);
        if (!$userPackage || !$userPackage->stripe_subscription_id) {
            return $this->notFound();
        }
        try {
            $subscription = \Stripe\Subscription::retrieve($userPackage->stripe_subscription_id);
            return response()->json([
                'success' => true,
                'status' => $subscription->status,
                'payment_collection_paused' => !empty($subscription->pause_collection),
                'pause_behavior' => $subscription->pause_collection->behavior ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Stripe subscription status failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not retrieve subscription status.'], 502);
        }
    }

    public function cancelSubscription(Request $request, $userPackageId)
    {
        $userPackage = $this->ownedPackage($userPackageId);
        if (!$userPackage || !$userPackage->stripe_subscription_id) {
            return $this->notFound();
        }
        try {
            $subscription = \Stripe\Subscription::retrieve($userPackage->stripe_subscription_id);
            if ($subscription->status !== 'canceled') {
                $subscription->cancel();
            }
            $userPackage->update(['status' => 'canceled', 'canceled_at' => now()]);
            return response()->json(['success' => true, 'message' => 'Subscription canceled successfully.']);
        } catch (\Throwable $e) {
            Log::error('Stripe subscription cancel failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not cancel subscription.'], 502);
        }
    }

    public function pausePaymentCollection(Request $request, $userPackageId)
    {
        $userPackage = $this->ownedPackage($userPackageId);
        if (!$userPackage || !$userPackage->stripe_subscription_id) {
            return $this->notFound();
        }
        try {
            \Stripe\Subscription::update($userPackage->stripe_subscription_id, [
                'pause_collection' => ['behavior' => 'mark_uncollectible'],
            ]);
            $userPackage->update(['status' => 'paused']);
            return response()->json(['success' => true, 'message' => 'Subscription paused successfully.']);
        } catch (\Throwable $e) {
            Log::error('Stripe subscription pause failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not pause subscription.'], 502);
        }
    }

    public function reactivatePaymentCollection(Request $request, $userPackageId)
    {
        $userPackage = $this->ownedPackage($userPackageId);
        if (!$userPackage || !$userPackage->stripe_subscription_id) {
            return $this->notFound();
        }
        try {
            \Stripe\Subscription::update($userPackage->stripe_subscription_id, [
                'pause_collection' => '',
            ]);
            $userPackage->update(['status' => 'active']);
            return response()->json(['success' => true, 'message' => 'Subscription reactivated successfully.']);
        } catch (\Throwable $e) {
            Log::error('Stripe subscription reactivate failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not reactivate subscription.'], 502);
        }
    }

    /** Own payment history only — the path userId must be the caller. */
    public function getCustomerTransactions($userId)
    {
        if ((int) $userId !== (int) Auth::guard('user')->id()) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $payments = Payment::where('user_id', $userId)
            ->latest()
            ->paginate(clampedPerPage(request()->input('per_page'), 15));
        return response()->json(['success' => true, 'data' => $payments]);
    }
}
