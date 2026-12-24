<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\AllowedOrigin;
use App\Models\JobCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    /**
     * Production-safe seeder (#41):
     * - First admin only from SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD env
     *   (no hardcoded password, no factory test user).
     * - Allowed origins from configured frontend/dashboard URLs.
     * - A small set of job categories if none exist yet.
     */
    public function run(): void
    {
        $adminEmail = env('SEED_ADMIN_EMAIL');
        $adminPassword = env('SEED_ADMIN_PASSWORD');
        if ($adminEmail && $adminPassword && Schema::hasTable('admins')) {
            $admin = Admin::firstOrNew(['email' => $adminEmail]);
            if (!$admin->exists) {
                $admin->name = env('SEED_ADMIN_NAME', 'Admin');
                $admin->password = Hash::make($adminPassword);
                if (Schema::hasColumn('admins', 'email_verified_at')) {
                    $admin->email_verified_at = now();
                }
                $admin->save();
            }
        }

        if (Schema::hasTable('allowed_origins')) {
            foreach (array_filter([config('app.frontend_url'), config('app.dashboard_url')]) as $origin) {
                $origin = rtrim($origin, '/');
                AllowedOrigin::firstOrCreate(['origin_url' => $origin]);
            }
        }

        if (Schema::hasTable('job_categories') && JobCategory::count() === 0) {
            foreach (['Care', 'Healthcare', 'Hospitality', 'Construction', 'Cleaning', 'Retail', 'Office & Admin', 'Driving'] as $name) {
                JobCategory::create(['name' => $name, 'status' => 'active']);
            }
        }
    }
}
