<?php

use Stripe\Stripe;
use App\Models\User;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PackageAddon;
use App\Models\UserPackageAddon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Validate a client-supplied return URL: only our own frontend/dashboard
 * origins (config/cors.php) are honoured, anything else falls back to the
 * default portal path (open-redirect / phishing guard, #4).
 */
function safeReturnUrl(?string $url, string $defaultPath): string
{
    $default = frontendUrl() . $defaultPath;
    if (!$url) {
        return $default;
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return $default;
    }
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (!in_array($origin, config('cors.allowed_origins', []), true)) {
        return $default;
    }
    return $url;
}

/**
 * Create a Stripe Checkout session. The amount is ALWAYS computed here
 * from the server-side package/invoice record (#4/#58) — any client-sent
 * amount/currency is ignored by callers and never reaches this helper.
 *
 * $data keys: user_id, payable_type ('Package'|'Invoice'|FQCN), payable_id,
 * discount_months, addon_ids, coupon_id, coupon_code, is_recurring,
 * business_name, success_url, cancel_url (origin-checked).
 */
function createStripeCheckoutSession(array $data): JsonResponse
{
    $userId = $data['user_id'] ?? null;
    $user = $userId ? User::find($userId) : null;
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
    }

    $payableTypeRaw = (string) ($data['payable_type'] ?? 'Package');
    $payableId = $data['payable_id'] ?? null;
    $discountMonths = max(1, (int) ($data['discount_months'] ?? $data['discountMonths'] ?? 1));
    $addonIds = array_values(array_unique(array_map('intval', $data['addon_ids'] ?? [])));
    $isRecurring = (bool) ($data['is_recurring'] ?? false);
    $businessName = $data['business_name'] ?? null;
    $currency = 'usd';

    // ---- Server-side amount ----
    $productName = null;
    $amount = null;
    $payableType = null;

    if (in_array($payableTypeRaw, ['Package', 'App\\Models\\Package'], true)) {
        $package = Package::find($payableId);
        if (!$package) {
            return response()->json(['success' => false, 'message' => 'Package not found.'], 404);
        }
        if ($package->type === 'private') {
            // Same rule as packagePurchase — the direct checkout endpoint
            // previously let anyone buy a private (custom-priced) package.
            $assigned = \App\Models\CustomPackageRequest::where('package_id', $package->id)
                ->where('user_id', $user->id)->exists();
            if (!$assigned) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to purchase this package.'], 403);
            }
        }
        $amount = $package->calculateDiscountedPrice($discountMonths);
        $productName = $package->name;
        $payableType = 'App\\Models\\Package';
    } elseif (in_array($payableTypeRaw, ['Invoice', 'App\\Models\\Invoice'], true)) {
        $invoice = Invoice::where('id', $payableId)
            ->where('employer_user_id', $user->id)
            ->first();
        if (!$invoice) {
            return response()->json(['success' => false, 'message' => 'Invoice not found.'], 404);
        }
        if (!in_array($invoice->status, ['sent', 'overdue'], true)) {
            return response()->json(['success' => false, 'message' => 'This invoice is not payable.'], 422);
        }
        $amount = (float) $invoice->total;
        $productName = 'Invoice ' . $invoice->invoice_number;
        $payableType = 'App\\Models\\Invoice';
        $isRecurring = false;
        $addonIds = [];
    } else {
        return response()->json(['success' => false, 'message' => 'Invalid payable type.'], 422);
    }

    // Addons priced server-side.
    $addons = collect();
    if (!empty($addonIds)) {
        $addons = PackageAddon::whereIn('id', $addonIds)->get();
        if ($addons->count() !== count($addonIds)) {
            return response()->json(['success' => false, 'message' => 'One or more addons were not found.'], 422);
        }
        $amount += (float) $addons->sum('price');
    }

    // ---- Coupon: validity + usage limit + association (#15) ----
    $coupon = null;
    if (!empty($data['coupon_id']) || !empty($data['coupon_code'])) {
        $coupon = !empty($data['coupon_id'])
            ? Coupon::find($data['coupon_id'])
            : Coupon::where('code', $data['coupon_code'])->first();

        if (!$coupon || !$coupon->isValid()) {
            return response()->json(['success' => false, 'message' => 'Coupon is invalid, expired, or its usage limit has been reached.'], 400);
        }
        if ($coupon->associations()->exists()) {
            $matches = $coupon->associations()
                ->where(function ($q) use ($user, $payableId, $payableType) {
                    $q->where(fn ($w) => $w->where('item_type', 'user')->where('item_id', $user->id));
                    // Package-scoped coupons only match package purchases —
                    // an invoice whose id collides with the package id must
                    // not inherit the discount.
                    if ($payableType === 'App\\Models\\Package') {
                        $q->orWhere(fn ($w) => $w->where('item_type', 'package')->where('item_id', (int) $payableId));
                    }
                })
                ->exists();
            if (!$matches) {
                return response()->json(['success' => false, 'message' => 'Coupon is not valid for this purchase.'], 400);
            }
        }
        $amount = round(max(0, $amount - $coupon->getDiscountAmount($amount)), 2);
    }

    $amount = round((float) $amount, 2);
    if ($amount <= 0) {
        return response()->json(['success' => false, 'message' => 'Payment amount must be greater than zero.'], 400);
    }

    $secret = config('services.stripe.secret');
    if (!$secret) {
        Log::error('Stripe secret is not configured.');
        return response()->json(['success' => false, 'message' => 'Payment is not configured. Please contact support.'], 503);
    }

    try {
        Stripe::setApiKey($secret);

        if (!$user->stripe_customer_id) {
            $customer = \Stripe\Customer::create(['email' => $user->email, 'name' => $user->name]);
            $user->forceFill(['stripe_customer_id' => $customer->id])->save();
        } else {
            try {
                \Stripe\Customer::retrieve($user->stripe_customer_id);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                if ($e->getHttpStatus() !== 404) {
                    throw $e;
                }
                $customer = \Stripe\Customer::create(['email' => $user->email, 'name' => $user->name]);
                $user->forceFill(['stripe_customer_id' => $customer->id])->save();
            }
        }

        $interval = $discountMonths === 12 ? 'year' : 'month';
        $intervalCount = $discountMonths === 12 ? 1 : $discountMonths;
        $recurring = $isRecurring ? ['interval' => $interval, 'interval_count' => $intervalCount] : null;

        $lineItems = [[
            'price_data' => [
                'currency' => $currency,
                'product_data' => ['name' => $productName],
                'unit_amount' => (int) round($amount * 100),
                'recurring' => $recurring,
            ],
            'quantity' => 1,
        ]];

        $successUrl = safeReturnUrl($data['success_url'] ?? null, '/payment/success');
        $cancelUrl = safeReturnUrl($data['cancel_url'] ?? null, '/payment/cancel');
        $separator = str_contains($successUrl, '?') ? '&' : '?';
        $successUrl .= $separator . 'session_id={CHECKOUT_SESSION_ID}';

        $session = \Stripe\Checkout\Session::create([
            'payment_method_types' => ['card'],
            'mode' => $isRecurring ? 'subscription' : 'payment',
            'customer' => $user->stripe_customer_id,
            'line_items' => $lineItems,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [
                'user_id' => (string) $user->id,
                'payable_type' => $payableType,
                'payable_id' => (string) $payableId,
                'discount_months' => (string) $discountMonths,
                'coupon_id' => $coupon ? (string) $coupon->id : '',
                'business_name' => (string) ($businessName ?? ''),
            ],
            'subscription_data' => $isRecurring ? [
                'metadata' => [
                    'user_id' => (string) $user->id,
                    'package_id' => (string) $payableId,
                    'discount_months' => (string) $discountMonths,
                    'coupon_id' => $coupon ? (string) $coupon->id : '',
                    'business_name' => (string) ($businessName ?? ''),
                ],
            ] : null,
        ]);

        // Payment record for BOTH modes so the webhook can reconcile (#16/#26).
        $payment = Payment::create([
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'status' => 'pending',
            'session_id' => $session->id,
            'payable_type' => $payableType,
            'payable_id' => $payableId,
            'business_name' => $businessName,
            'coupon_id' => $coupon?->id,
            'discount_months' => $discountMonths,
        ]);

        if (!empty($addonIds) && $payableType === 'App\\Models\\Package') {
            createUserPackageAddons($user->id, (int) $payableId, $addonIds, $payment->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Checkout session created.',
            'session_url' => $session->url,
            'session_id' => $session->id,
            'amount' => $amount,
            'currency' => strtoupper($currency),
        ]);
    } catch (\Throwable $e) {
        Log::error('Stripe checkout session failed: ' . $e->getMessage());
        return response()->json(['success' => false, 'message' => 'Payment processing failed. Please try again.'], 502);
    }
}

function createUserPackageAddons(int $userId, int $packageId, array $addonIds, $purchaseId): void
{
    foreach ($addonIds as $addonId) {
        UserPackageAddon::create([
            'user_id' => $userId,
            'package_id' => $packageId,
            'addon_id' => $addonId,
            'purchase_id' => $purchaseId,
        ]);
    }
}
