<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateUser;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Api\Global\ReviewController;
use App\Http\Controllers\Api\Server\ServerStatusController;
use App\Http\Controllers\Api\Global\BlogController;
use App\Http\Controllers\Api\Global\JobPost\GlobalPostJobController;
use App\Http\Controllers\Api\User\Package\UserPackageController;
use App\Http\Controllers\Api\Admin\JobCategory\JobCategoryController;
use App\Http\Controllers\Api\Global\HiringRequest\HiringRequestController;
use App\Http\Controllers\Api\User\PackageAddon\UserPackageAddonController;

if (file_exists($userRoutes = __DIR__.'/InitialRoutes/users.php')) {
    require $userRoutes;
}

if (file_exists($adminRoutes = __DIR__.'/InitialRoutes/admins.php')) {
    require $adminRoutes;
}

if (file_exists($userRoutes = __DIR__.'/users.php')) {
    require $userRoutes;
}

if (file_exists($adminRoutes = __DIR__.'/admins.php')) {
    require $adminRoutes;
}

if (file_exists($stripeRoutes = __DIR__.'/Gateways/stripe.php')) {
    require $stripeRoutes;
}

// Admin-only health summary (#9) — was public with a blocking queue:listen.
Route::middleware(AuthenticateAdmin::class)
    ->get('/server-status', [ServerStatusController::class, 'checkStatus']);

// Public bootstrap config for portal/dashboard: publishable values only
// (site name/URLs, contact email, Stripe publishable key, Google client
// ID) — never any secret. Dashboard settings override .env.
Route::get('/public-config', [\App\Http\Controllers\Api\SystemSettings\SystemSettingController::class, 'publicConfig'])
    ->middleware('throttle:60,1');

Route::get('global/packages', [UserPackageController::class, 'index']);
Route::get('global/package/{id}', [UserPackageController::class, 'show']);

Route::prefix('global/')->group(function () {
    Route::get('package-addons/', [UserPackageAddonController::class, 'index']);
    Route::get('package-addons/{id}', [UserPackageAddonController::class, 'show']);

    Route::get('job-categories', [JobCategoryController::class, 'getJobCategories']);
    Route::get('industries', [JobCategoryController::class, 'getJobCategories']);
    Route::get('get/all/industry-and-category', [JobCategoryController::class, 'getIndustryCategories']);

    // Public blog read API (#33)
    Route::get('blogs', [BlogController::class, 'index']);
    Route::get('blogs/categories', [BlogController::class, 'categories']);
    Route::get('blogs/{slug}', [BlogController::class, 'show']);

    Route::get('/jobs', [GlobalPostJobController::class, 'index']);
    Route::get('/jobs/{id}', [GlobalPostJobController::class, 'show']);

    Route::post('/contact', [\App\Http\Controllers\Api\Global\PublicCommunicationController::class, 'submitContact'])
        ->middleware('throttle:5,1');
    Route::post('/newsletter/subscribe', [\App\Http\Controllers\Api\Global\PublicCommunicationController::class, 'subscribeNewsletter'])
        ->middleware('throttle:5,1');
    Route::get('/newsletter/unsubscribe', [\App\Http\Controllers\Api\Global\PublicCommunicationController::class, 'unsubscribeNewsletter'])
        ->middleware('throttle:10,1');

    // Authenticated employer actions (were public: PII leak #7, fake
    // reviews #8, unauthenticated hiring requests).
    Route::middleware(AuthenticateUser::class)->group(function () {
        Route::get('/request-quotes/{HiringRequestId}/job-seekers', [HiringRequestController::class, 'getJobSeekersByHiringRequest']);
        Route::post('/request-quote', [HiringRequestController::class, 'store'])->middleware('throttle:20,1');
        Route::post('request-quote/{HiringRequestId}/add-reviews', [ReviewController::class, 'addReviewsForHiringRequest'])
            ->middleware('throttle:20,1');
        Route::post('job-seeker/{jobSeekerId}/add-review', [ReviewController::class, 'addReviewForJobSeeker'])
            ->middleware('throttle:20,1');
    });
});
