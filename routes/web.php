<?php

use Illuminate\Support\Facades\Route;

// API-only application. The former public /clear-cache, /send-test-email
// and /files/{path} routes were removed (#6/#9/#98); cache management is
// an Artisan/deploy task and files are served through authenticated
// download endpoints only.
Route::get('/', function () {
    return response()->json([
        'success' => true,
        'message' => 'Mustafiz Foundation API',
    ]);
});
