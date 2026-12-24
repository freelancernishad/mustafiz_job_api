<?php

namespace App\Providers;

use App\Services\SystemSettingsManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * Dashboard-managed system settings (allowlisted keys only) override
     * .env at boot: mail, S3, Stripe, Google client ID, JWT lifetime,
     * app URLs/name, contact email and CORS origins. JWT_SECRET,
     * APP_KEY, DB_* and APP_DEBUG are never dashboard-managed and are
     * not touched here. Nothing is written to $_ENV or the .env file.
     */
    public function boot()
    {
        try {
            app(SystemSettingsManager::class)->apply();
        } catch (\Throwable $e) {
            // DB not ready (fresh deploy / migration pending): fall back
            // to plain .env config and keep the application running.
            \Log::error('Error loading system settings: ' . $e->getMessage());
        }
    }

    public function register()
    {
        //
    }
}
