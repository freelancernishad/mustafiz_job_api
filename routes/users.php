<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateUser;
use App\Http\Controllers\Api\Global\ReviewController;
use App\Http\Controllers\Api\Auth\User\AuthUserController;
use App\Http\Controllers\Api\JobSeeker\JobSeekerController;
use App\Http\Controllers\Api\JobSeeker\JobApplicationController;
use App\Http\Controllers\Api\Auth\User\UserPasswordResetController;
use App\Http\Controllers\Api\User\HiringConsultationRequestController;
use App\Http\Controllers\Api\User\UserManagement\UserProfileController;
use App\Http\Controllers\Api\Global\HiringRequest\HiringRequestController;
use App\Http\Controllers\Api\Admin\JobSeeker\JobSeekerHiringRequestController;

Route::prefix('auth/user')->group(function () { // Prefix for job seeker routes
    Route::post('register', [AuthUserController::class, 'register'])->middleware('throttle:5,1')->name('user.register');
    Route::post('login', [AuthUserController::class, 'login'])->middleware('throttle:10,1')->name('user.login');
    Route::post('/verify-otp', [AuthUserController::class, 'verifyOtp'])->middleware('throttle:10,1');
    Route::post('/resend-otp', [AuthUserController::class, 'resendOtp'])->middleware('throttle:3,1');

    Route::middleware(AuthenticateUser::class)->group(function () { // Applying user authentication middleware
        Route::post('logout', [AuthUserController::class, 'logout']);
        Route::get('me', [AuthUserController::class, 'me']);
        Route::post('/change-password', [AuthUserController::class, 'changePassword']);
        Route::get('check-token', [AuthUserController::class, 'checkToken']);
    });
});


Route::post('user/password/email', [UserPasswordResetController::class, 'sendResetLinkEmail'])->middleware('throttle:5,1');
Route::post('user/password/reset', [UserPasswordResetController::class, 'reset'])->middleware('throttle:5,1');



Route::prefix('user')->group(function () {
    Route::middleware(AuthenticateUser::class)->group(function () {




        Route::post('/certificate/upload', [UserProfileController::class, 'upload']);



        Route::get('/employer/overview', [UserProfileController::class, 'EmployerOverview']);





        Route::get('/profile', [UserProfileController::class, 'getProfile']);
        Route::put('/update-profile', [UserProfileController::class, 'updateProfile']);
        Route::post('/update-profile-picture', [UserProfileController::class, 'updateProfilePicture']);
        Route::post('/update-resume', [JobSeekerController::class, 'updateResume']);
        Route::get('/download-resume', [JobSeekerController::class, 'downloadResume']);

        Route::get('/reviews', [ReviewController::class, 'getMyReviews']);
        Route::delete('/delete-account', [AuthUserController::class, 'deleteAccount'])->middleware('throttle:5,1');



        Route::post('/join-waiting-list', [JobApplicationController::class, 'join_waiting_list']);
        Route::post('/job-apply', [JobApplicationController::class, 'join_waiting_list']);

        Route::get('/waiting-lists', [JobApplicationController::class, 'getWaitingLists']);
        Route::get('/job-applications', [JobApplicationController::class, 'getWaitingLists']);






        Route::post('/apply/jobs', [JobApplicationController::class, 'applyForPostedJob']);
        Route::get('/list/applied-jobs', [JobApplicationController::class, 'getPostedJobApplications']);






        Route::get('hiring-request', [JobSeekerHiringRequestController::class, 'index']);

        Route::post('/hiring-request', [HiringRequestController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/request-quote', [HiringRequestController::class, 'store'])->middleware('throttle:20,1');


          Route::post('/hiring-consultation-requests', [HiringConsultationRequestController::class, 'store']);
            Route::get('/hiring-consultation-requests', [HiringConsultationRequestController::class, 'index']);

        // Saved Jobs
        Route::get('/saved-jobs', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'savedJobs']);
        Route::post('/saved-jobs/toggle', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'toggleSavedJob']);

        // Job Alerts
        Route::get('/job-alerts', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'jobAlerts']);
        Route::post('/job-alerts', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'storeJobAlert']);
        Route::delete('/job-alerts/{id}', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'deleteJobAlert']);

        // In-App Notifications
        Route::get('/notifications', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'notifications']);
        Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'markNotificationRead']);
        Route::post('/notifications/read-all', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'markAllNotificationsRead']);

        // Settings
        Route::get('/settings', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'getSettings']);
        Route::put('/settings', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'updateSettings']);

        // Employer Invoices
        Route::get('/invoices', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'employerInvoices']);
        Route::get('/invoices/{id}', [\App\Http\Controllers\Api\User\UserFeaturesController::class, 'employerInvoiceShow']);





    });
});


// Portal my-reviews path (#56) — same handler as GET /user/reviews.
Route::middleware(AuthenticateUser::class)
    ->get('jobseeker/reviews', [ReviewController::class, 'getMyReviews']);
