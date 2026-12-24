<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateUser;
use App\Http\Controllers\Api\Gateway\Stripe\StripeController;
use App\Http\Controllers\Api\Global\StripeSubscriptionController;

// Signature-verified webhook is the only public Stripe route (#5).
Route::post('/stripe/webhook', [StripeController::class, 'handleWebhook']);

Route::middleware(AuthenticateUser::class)->group(function () {
    Route::post('/stripe/create-checkout-session', [StripeController::class, 'createCheckoutSession'])
        ->middleware('throttle:20,1');
    Route::post('/user/invoices/{invoiceId}/pay', [StripeController::class, 'payInvoice'])
        ->middleware('throttle:20,1');

    Route::get('/subscription/status/{userPackageId}', [StripeSubscriptionController::class, 'checkSubscriptionStatus']);
    Route::post('/subscription/cancel/{userPackageId}', [StripeSubscriptionController::class, 'cancelSubscription']);
    Route::post('/subscription/pause/{userPackageId}', [StripeSubscriptionController::class, 'pausePaymentCollection']);
    Route::post('/subscription/reactivate/{userPackageId}', [StripeSubscriptionController::class, 'reactivatePaymentCollection']);

    Route::get('/stripe/transactions/{userId}', [StripeSubscriptionController::class, 'getCustomerTransactions']);
    // Removed: create/confirm-payment-intent (client amount), stripe/events,
    // recall-webhook, get-stripe-invoice, send-stripe-webhook (debug/IDOR).
});
