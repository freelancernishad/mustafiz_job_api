<?php

namespace App\Providers;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use App\Models\SystemSetting;
use Illuminate\Database\QueryException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        try {
            // Load all system settings into config
            $settings = SystemSetting::all()->pluck('value', 'key');

            foreach ($settings as $key => $value) {
                Config::set($key, $value);
                $_ENV[$key] = $value; // Optional for global environment override
            }

            // Explicitly configure email settings
            $this->configureMailSettings($settings);

            // Explicitly configure S3 filesystem settings
            $this->configureS3Settings($settings);

        } catch (QueryException $e) {
            // Log the error but continue running the application
            \Log::error('Error loading system settings: ' . $e->getMessage());
        }
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Register any application services.
    }

    /**
     * Configure mail settings dynamically.
     *
     * @param \Illuminate\Support\Collection $settings
     * @return void
     */
    protected function configureMailSettings($settings)
    {
        $mailer = $settings->get('MAIL_MAILER');
        if ($mailer) {
            Config::set('mail.default', $mailer);
            Config::set('mail.mailer', $mailer);
        }

        $host = $settings->get('MAIL_HOST');
        $port = $settings->get('MAIL_PORT');
        $username = $settings->get('MAIL_USERNAME');
        $password = $settings->get('MAIL_PASSWORD');
        $encryption = $settings->get('MAIL_ENCRYPTION');
        $fromAddress = $settings->get('MAIL_FROM_ADDRESS');
        $fromName = $settings->get('MAIL_FROM_NAME');

        if ($host !== null && $host !== '') {
            Config::set('mail.mailers.smtp.host', $host);
            Config::set('mail.host', $host);
        }
        if ($port !== null && $port !== '') {
            Config::set('mail.mailers.smtp.port', (int) $port);
            Config::set('mail.port', (int) $port);
        }
        if ($username !== null && $username !== '') {
            Config::set('mail.mailers.smtp.username', $username);
            Config::set('mail.username', $username);
        }
        if ($password !== null && $password !== '') {
            Config::set('mail.mailers.smtp.password', $password);
            Config::set('mail.password', $password);
        }
        if ($encryption !== null && $encryption !== '') {
            Config::set('mail.mailers.smtp.encryption', $encryption);
            Config::set('mail.encryption', $encryption);
            // Symfony Mailer (Laravel 11) uses smtps for SSL on port 465
            if (strtolower($encryption) === 'ssl') {
                Config::set('mail.mailers.smtp.scheme', 'smtps');
            }
        }
        if ($fromAddress !== null && $fromAddress !== '') {
            Config::set('mail.from.address', $fromAddress);
        }
        if ($fromName !== null && $fromName !== '') {
            Config::set('mail.from.name', $fromName);
        }

        \Illuminate\Support\Facades\Mail::purge('smtp');
    }

    /**
     * Configure S3 filesystem settings dynamically from system_settings.
     *
     * @param \Illuminate\Support\Collection $settings
     * @return void
     */
    protected function configureS3Settings($settings)
    {
        $map = [
            'filesystems.disks.s3.key' => 'AWS_ACCESS_KEY_ID',
            'filesystems.disks.s3.secret' => 'AWS_SECRET_ACCESS_KEY',
            'filesystems.disks.s3.region' => 'AWS_DEFAULT_REGION',
            'filesystems.disks.s3.bucket' => 'AWS_BUCKET',
            'filesystems.disks.s3.endpoint' => 'AWS_ENDPOINT',
        ];

        $updated = false;

        foreach ($map as $configKey => $settingKey) {
            $value = $settings->get($settingKey);
            if ($value !== null && $value !== '') {
                Config::set($configKey, $value);
                $updated = true;
            }
        }

        $url = $settings->get('AWS_URL') ?: $settings->get('AWS_FILE_LOAD_BASE');
        if ($url !== null && $url !== '') {
            Config::set('filesystems.disks.s3.url', rtrim($url, '/'));
            $updated = true;
        }

        if ($settings->has('AWS_USE_PATH_STYLE_ENDPOINT')) {
            $pathStyle = filter_var($settings->get('AWS_USE_PATH_STYLE_ENDPOINT'), FILTER_VALIDATE_BOOLEAN);
            Config::set('filesystems.disks.s3.use_path_style_endpoint', $pathStyle);
            $updated = true;
        }

        if ($updated) {
            \Illuminate\Support\Facades\Storage::forgetDisk('s3');
        }
    }
}
