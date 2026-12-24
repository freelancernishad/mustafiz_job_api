<?php

namespace App\Http\Controllers\Api\Gateway\Stripe;

use Carbon\Carbon;
use Stripe\Stripe;
use Stripe\Webhook;
use App\Models\User;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\UserPackage;
use App\Models\CouponUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;

class StripeController extends Controller
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    /**
     * Authenticated checkout. Client-sent amount/currency are ignored —
     * the helper prices everything from the DB record (#4).
     */
    public function createCheckoutSession(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payable_type' => 'nullable|string|in:Package,Invoice,App\\Models\\Package,App\\Models\\Invoice',
            'payable_id' => 'required|integer|min:1',
            'package_id' => 'nullable|integer|min:1',
            'invoice_id' => 'nullable|integer|min:1',
            'discount_months' => 'nullable|integer|min:1|max:36',
            'addon_ids' => 'nullable|array|max:20',
            'addon_ids.*' => 'integer|exists:package_addons,id',
            'coupon_id' => 'nullable|integer|exists:coupons,id',
            'coupon_code' => 'nullable|string|max:100',
            'business_name' => 'nullable|string|max:255',
            'is_recurring' => 'nullable|boolean',
            'success_url' => 'nullable|url|max:2048',
            'cancel_url' => 'nullable|url|max:2048',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $data['user_id'] = Auth::guard('user')->id();
        $data['payable_type'] = $data['payable_type'] ?? 'Package';

        return createStripeCheckoutSession($data);
    }

    /** Pay-now for an employer invoice — amount from the invoice (#58). */
    public function payInvoice(Request $request, $invoiceId)
    {
        $validator = Validator::make($request->all(), [
            'success_url' => 'nullable|url|max:2048',
            'cancel_url' => 'nullable|url|max:2048',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        return createStripeCheckoutSession([
            'user_id' => Auth::guard('user')->id(),
            'payable_type' => 'Invoice',
            'payable_id' => (int) $invoiceId,
            'success_url' => $request->input('success_url'),
            'cancel_url' => $request->input('cancel_url'),
        ]);
    }

    public function handleWebhook(Request $request)
    {
        $endpointSecret = config('services.stripe.webhook_secret');
        if (!$endpointSecret) {
            Log::error('Stripe webhook secret is not configured.');
            return response()->json(['success' => false, 'message' => 'Webhook not configured.'], 503);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature'),
                $endpointSecret
            );
        } catch (\Throwable $e) {
            Log::warning('Stripe webhook signature verification failed.');
            return response()->json(['success' => false, 'message' => 'Invalid webhook signature.'], 400);
        }

        // Idempotency (#16): each Stripe event is processed at most once.
        try {
            DB::table('stripe_events')->insert([
                'event_id' => $event->id,
                'type' => $event->type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => true, 'message' => 'Event already processed.'], 200);
        }

        try {
            switch ($event->type) {
                case 'checkout.session.completed':
                    $this->handleCheckoutCompleted($event->data->object);
                    break;
                case 'invoice.payment_succeeded':
                    $this->handleInvoicePaymentSucceeded($event->data->object);
                    break;
                case 'invoice.payment_failed':
                    $this->handleInvoicePaymentFailed($event->data->object);
                    break;
                case 'customer.subscription.deleted':
                    UserPackage::where('stripe_subscription_id', $event->data->object->id)
                        ->update(['status' => 'canceled', 'canceled_at' => now()]);
                    break;
                default:
                    Log::info('Unhandled Stripe event type: ' . $event->type);
            }
        } catch (\Throwable $e) {
            // Allow Stripe to retry: forget the idempotency marker.
            DB::table('stripe_events')->where('event_id', $event->id)->delete();
            Log::error('Stripe webhook processing failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Webhook processing failed.'], 500);
        }

        return response()->json(['success' => true, 'message' => 'Webhook handled.'], 200);
    }

    private function handleCheckoutCompleted($session): void
    {
        $payment = Payment::where('session_id', $session->id)->first();
        if (!$payment) {
            Log::warning('Stripe checkout completed for unknown session.');
            return;
        }
        if ($payment->status === 'completed') {
            return;
        }

        // Amount + payment status verification before activation (#16).
        $paidCents = (int) ($session->amount_total ?? 0);
        $expectedCents = (int) round(((float) $payment->amount) * 100);
        // Subscriptions too: an unpaid one is activated later by
        // invoice.payment_succeeded, once the money has really arrived.
        $payStatus = $session->payment_status ?? null;
        $isPaid = $payStatus === 'paid'
            || ($session->mode === 'subscription' && $payStatus === 'no_payment_required');
        if (!$isPaid) {
            Log::warning('Stripe checkout session not paid; not activating.', ['payment_id' => $payment->id]);
            return;
        }
        if ($paidCents !== $expectedCents) {
            Log::error('Stripe checkout amount mismatch; not activating.', [
                'payment_id' => $payment->id,
                'expected_cents' => $expectedCents,
                'paid_cents' => $paidCents,
            ]);
            $payment->update(['status' => 'failed']);
            return;
        }

        // Double-pay / stale-link guards (deep audit): a second checkout
        // session for an already-paid invoice, a cancelled invoice, an
        // already-paid hiring quote, or a coupon whose usage limit was
        // consumed by an earlier session must not silently complete.
        // The money was taken by Stripe, so flag for refund instead of
        // activating anything.
        $flagReason = null;
        if ($payment->coupon_id) {
            $coupon = Coupon::find($payment->coupon_id);
            if ($coupon && $coupon->usage_limit
                && $coupon->usages()->where('payment_id', '!=', $payment->id)->count() >= $coupon->usage_limit) {
                $flagReason = 'coupon usage limit already reached';
            }
        }
        if (!$flagReason && $payment->payable_type === 'App\\Models\\Invoice') {
            $invoice = Invoice::find($payment->payable_id);
            if (!$invoice || !in_array($invoice->status, ['sent', 'overdue'], true)) {
                $flagReason = 'invoice is not payable (already paid/cancelled/draft)';
            }
        }
        if (!$flagReason && $payment->payable_type === 'App\\Models\\HiringRequest') {
            $alreadyPaid = Payment::where('payable_type', 'App\\Models\\HiringRequest')
                ->where('payable_id', $payment->payable_id)
                ->where('status', 'completed')
                ->where('id', '!=', $payment->id)
                ->where('paid_at', '>=', $payment->created_at)
                ->exists();
            if ($alreadyPaid) {
                $flagReason = 'hiring request already paid via another session';
            }
        }
        if ($flagReason) {
            Log::error('Stripe checkout flagged for refund: ' . $flagReason, ['payment_id' => $payment->id]);
            $payment->update(['status' => 'needs_refund', 'paid_at' => now(),
                'transaction_id' => $session->payment_intent ?? $payment->transaction_id]);
            return;
        }

        DB::transaction(function () use ($payment, $session) {
            $payment->update([
                'status' => 'completed',
                'paid_at' => now(),
                // Subscription sessions have no payment_intent; keep the invoice
                // id so the matching invoice event is recognised.
                'transaction_id' => $session->payment_intent ?? $session->invoice ?? $payment->transaction_id,
            ]);

            $this->recordCouponUsage($payment);

            if ($payment->payable_type === 'App\\Models\\Package') {
                $months = max(1, (int) ($payment->discount_months ?? 1));
                $userPackage = UserPackage::updateOrCreate(
                    ['id' => $payment->user_package_id],
                    [
                        'user_id' => $payment->user_id,
                        'package_id' => $payment->payable_id,
                        'business_name' => $payment->business_name,
                        'started_at' => now(),
                        'ends_at' => now()->addMonths($months),
                        'stripe_subscription_id' => $session->subscription ?? null,
                        'stripe_customer_id' => $session->customer ?? null,
                        'status' => 'active',
                    ]
                );
                $payment->update(['user_package_id' => $userPackage->id]);
            } elseif ($payment->payable_type === 'App\\Models\\HiringRequest') {
                \App\Models\HiringRequest::where('id', $payment->payable_id)
                    ->whereNotIn('status', ['completed', 'canceled', 'cancelled'])
                    ->update(['status' => 'confirmed']);
            } elseif ($payment->payable_type === 'App\\Models\\Invoice') {
                Invoice::where('id', $payment->payable_id)
                    ->whereIn('status', ['sent', 'overdue'])
                    ->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                        'payment_reference' => $session->payment_intent ?? $session->id,
                    ]);
            }
        });
    }

    private function handleInvoicePaymentSucceeded($invoice): void
    {
        if (empty($invoice->subscription)) {
            return;
        }

        $transactionId = $invoice->payment_intent ?? $invoice->id;
        $userPackage = UserPackage::where('stripe_subscription_id', $invoice->subscription)->first();

        if (!$userPackage) {
            $subscription = \Stripe\Subscription::retrieve($invoice->subscription);
            $packageId = $subscription->metadata->package_id ?? null;
            $userId = $subscription->metadata->user_id ?? null;
            $user = $userId ? User::find($userId)
                : User::where('stripe_customer_id', $subscription->customer)->first();

            if (!$user || !$packageId) {
                Log::error('Stripe subscription invoice: user/package not found.');
                return;
            }

            $months = max(1, (int) ($subscription->metadata->discount_months ?? 1));
            $userPackage = UserPackage::create([
                'user_id' => $user->id,
                'package_id' => $packageId,
                'business_name' => $subscription->metadata->business_name ?? null,
                'started_at' => now(),
                'ends_at' => now()->addMonths($months),
                'stripe_subscription_id' => $invoice->subscription,
                'stripe_customer_id' => $subscription->customer,
                'status' => 'active',
            ]);

            // Complete the pending checkout payment + coupon usage if present.
            $pending = Payment::where('user_id', $user->id)
                ->where('payable_type', 'App\\Models\\Package')
                ->where('payable_id', $packageId)
                ->where('status', 'pending')
                ->latest()
                ->first();
            if ($pending) {
                $pending->update(['status' => 'completed', 'paid_at' => now(), 'user_package_id' => $userPackage->id,
                    'transaction_id' => $transactionId]);
                $this->recordCouponUsage($pending);
                return; // the pending payment row already records this charge
            }
        }

        // The checkout event already recorded the first charge, possibly under
        // the invoice id or a locally generated id: never count it twice.
        $recorded = Payment::whereIn('transaction_id', array_filter([$transactionId, $invoice->id ?? null]))
            ->where('status', 'completed')->first();
        if (!$recorded && ($invoice->billing_reason ?? null) === 'subscription_create') {
            $recorded = Payment::where('user_package_id', $userPackage->id)
                ->where('status', 'completed')->whereNotNull('session_id')
                ->where('transaction_id', 'not like', 'pi\_%')
                ->where('transaction_id', 'not like', 'in\_%')
                ->latest('id')->first();
        }
        if ($recorded) {
            $recorded->update(['transaction_id' => $transactionId]);
        } else {
            Payment::create([
                'user_id' => $userPackage->user_id,
                'gateway' => 'stripe',
                'amount' => ($invoice->amount_paid ?? 0) / 100,
                'currency' => strtoupper((string) ($invoice->currency ?? 'usd')),
                'status' => 'completed',
                'paid_at' => now(),
                'transaction_id' => $transactionId,
                'payable_type' => 'App\\Models\\Package',
                'payable_id' => $userPackage->package_id,
                'user_package_id' => $userPackage->id,
                'business_name' => $userPackage->business_name,
            ]);
        }

        $periodEnd = $invoice->lines->data[0]->period->end ?? null;
        $userPackage->update([
            // A canceled subscription must not be resurrected by a late
            // renewal invoice event.
            'status' => $userPackage->status === 'canceled' ? 'canceled' : 'active',
            'next_billing_at' => $periodEnd ? Carbon::createFromTimestamp($periodEnd) : $userPackage->next_billing_at,
            'ends_at' => $periodEnd ? Carbon::createFromTimestamp($periodEnd) : $userPackage->ends_at,
        ]);
    }

    private function handleInvoicePaymentFailed($invoice): void
    {
        if (empty($invoice->subscription)) {
            return;
        }
        $userPackage = UserPackage::where('stripe_subscription_id', $invoice->subscription)->first();
        if (!$userPackage) {
            return;
        }
        Payment::create([
            'user_id' => $userPackage->user_id,
            'gateway' => 'stripe',
            'amount' => ($invoice->amount_due ?? 0) / 100,
            'currency' => strtoupper((string) ($invoice->currency ?? 'usd')),
            'status' => 'failed',
            'transaction_id' => $invoice->payment_intent ?? $invoice->id,
            'payable_type' => 'App\\Models\\Package',
            'payable_id' => $userPackage->package_id,
            'user_package_id' => $userPackage->id,
            'business_name' => $userPackage->business_name,
        ]);
    }

    private function recordCouponUsage(Payment $payment): void
    {
        if (!$payment->coupon_id) {
            return;
        }
        CouponUsage::firstOrCreate(
            ['coupon_id' => $payment->coupon_id, 'user_id' => $payment->user_id, 'payment_id' => $payment->id],
            ['used_at' => now()]
        );
    }
}
