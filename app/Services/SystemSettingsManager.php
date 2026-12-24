<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\SystemSetting;
use App\Models\SystemSettingAudit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for dashboard-managed system settings.
 *
 * Precedence: dashboard (system_settings table) > .env > config default.
 * DB_*, APP_KEY, JWT_SECRET and APP_DEBUG are deliberately NOT here:
 * they can never be read or written through the settings API.
 *
 * Secrets are encrypted at rest (Crypt via SystemSetting) and are never
 * returned by payload() — only is_set + a masked hint.
 */
class SystemSettingsManager
{
    /**
     * Built-in defaults, mirroring the config/*.php fallbacks, used when
     * neither the dashboard nor .env provides a value.
     */
    public const DEFAULTS = [
        'STRIPE_MODE' => null, // derived from key prefix, else 'test'
        'STRIPE_PUBLISHABLE_KEY' => null,
        'STRIPE_SECRET' => null,
        'STRIPE_WEBHOOK_SECRET' => null,
        'GOOGLE_CLIENT_ID' => null,
        'MAIL_MAILER' => 'log',
        'MAIL_HOST' => '127.0.0.1',
        'MAIL_PORT' => '2525',
        'MAIL_USERNAME' => null,
        'MAIL_PASSWORD' => null,
        'MAIL_ENCRYPTION' => 'tls',
        'MAIL_FROM_ADDRESS' => 'hello@example.com',
        'MAIL_FROM_NAME' => 'Example',
        'AWS_ACCESS_KEY_ID' => null,
        'AWS_SECRET_ACCESS_KEY' => null,
        'AWS_DEFAULT_REGION' => 'us-east-1',
        'AWS_BUCKET' => null,
        'AWS_URL' => null,
        'AWS_ENDPOINT' => null,
        'AWS_USE_PATH_STYLE_ENDPOINT' => 'false',
        'AWS_FILE_LOAD_BASE' => null,
        'JWT_TTL' => '60',
        'APP_NAME' => 'Laravel',
        'APP_URL' => 'http://localhost',
        'FRONTEND_URL' => 'https://job.mustafiz.org',
        'DASHBOARD_URL' => 'https://job-admin.mustafiz.org',
        'CONTACT_EMAIL' => 'info@mustafiz.org',
        'ALLOWED_ORIGINS' => '',
    ];

    /** Dashboard rows (decrypted), key => value. Empty if table missing. */
    public function dashboardValues(): array
    {
        try {
            if (!Schema::hasTable('system_settings')) {
                return [];
            }
            return SystemSetting::allowedSettings()
                ->filter(fn ($v) => $v !== null && $v !== '')
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** .env value for a key, or null. Never used for non-allowlisted keys. */
    public function envValue(string $key): ?string
    {
        if (!SystemSetting::isAllowed($key)) {
            return null;
        }
        // With `php artisan config:cache` .env is not loaded, so env() is empty
        // and every .env value would be lost. The cached copy is used instead.
        $value = app()->configurationIsCached() ? config("managed_settings.$key") : env($key);
        if ($value === null || $value === '') {
            return null;
        }
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * Effective value + source for every allowlisted key.
     * Returns key => ['value' => ?string, 'source' => dashboard|env|default|unset]
     */
    public function effective(?array $dashboard = null): array
    {
        $dashboard ??= $this->dashboardValues();
        $out = [];
        foreach (SystemSetting::ALLOWED_KEYS as $key) {
            if (isset($dashboard[$key]) && $dashboard[$key] !== '') {
                $out[$key] = ['value' => (string) $dashboard[$key], 'source' => 'dashboard'];
            } elseif (($env = $this->envValue($key)) !== null) {
                $out[$key] = ['value' => $env, 'source' => 'env'];
            } elseif (isset(self::DEFAULTS[$key]) && self::DEFAULTS[$key] !== null && self::DEFAULTS[$key] !== '') {
                $out[$key] = ['value' => self::DEFAULTS[$key], 'source' => 'default'];
            } else {
                $out[$key] = ['value' => null, 'source' => 'unset'];
            }
        }
        return $out;
    }

    public function effectiveValue(string $key, ?array $dashboard = null): ?string
    {
        return $this->effective($dashboard)[$key]['value'] ?? null;
    }

    /** Effective Stripe mode: explicit setting, else key prefix, else test. */
    public function stripeMode(?array $dashboard = null): string
    {
        $eff = $this->effective($dashboard);
        $mode = $eff['STRIPE_MODE']['value'] ?? null;
        if (in_array($mode, ['test', 'live'], true)) {
            return $mode;
        }
        foreach (['STRIPE_SECRET', 'STRIPE_PUBLISHABLE_KEY'] as $key) {
            $value = $eff[$key]['value'] ?? '';
            if (str_contains((string) $value, '_live_')) {
                return 'live';
            }
            if (str_contains((string) $value, '_test_')) {
                return 'test';
            }
        }
        return 'test';
    }

    /**
     * Push effective settings into runtime config. Called at boot
     * (AppServiceProvider) and again after a successful update, so a
     * change applies from the next request without touching .env.
     * Only allowlisted keys are mapped — JWT_SECRET / APP_KEY /
     * app.debug / DB config are never touched here.
     */
    public function apply(): void
    {
        $eff = $this->effective();
        $v = fn (string $key) => $eff[$key]['value'];

        // Stripe / Google (helpers read config('services.*'))
        Config::set('services.stripe.mode', $this->stripeMode());
        Config::set('services.stripe.publishable', $v('STRIPE_PUBLISHABLE_KEY'));
        Config::set('services.stripe.secret', $v('STRIPE_SECRET'));
        Config::set('services.stripe.webhook_secret', $v('STRIPE_WEBHOOK_SECRET'));
        Config::set('services.google.client_id', $v('GOOGLE_CLIENT_ID'));

        // Mail
        Config::set('mail.default', $v('MAIL_MAILER'));
        Config::set('mail.mailer', $v('MAIL_MAILER'));
        Config::set('mail.mailers.smtp.host', $v('MAIL_HOST'));
        Config::set('mail.host', $v('MAIL_HOST'));
        Config::set('mail.mailers.smtp.port', (int) $v('MAIL_PORT'));
        Config::set('mail.port', (int) $v('MAIL_PORT'));
        Config::set('mail.mailers.smtp.username', $v('MAIL_USERNAME'));
        Config::set('mail.username', $v('MAIL_USERNAME'));
        Config::set('mail.mailers.smtp.password', $v('MAIL_PASSWORD'));
        Config::set('mail.password', $v('MAIL_PASSWORD'));
        $encryption = $v('MAIL_ENCRYPTION');
        $encryption = ($encryption === null || strtolower((string) $encryption) === 'null')
            ? null : strtolower((string) $encryption);
        Config::set('mail.mailers.smtp.encryption', $encryption);
        Config::set('mail.encryption', $encryption);
        // Symfony Mailer uses smtps scheme for SSL (port 465).
        Config::set('mail.mailers.smtp.scheme', $encryption === 'ssl' ? 'smtps' : null);
        Config::set('mail.from.address', $v('MAIL_FROM_ADDRESS'));
        Config::set('mail.from.name', $v('MAIL_FROM_NAME'));
        \Illuminate\Support\Facades\Mail::purge('smtp');

        // S3 filesystem
        Config::set('filesystems.disks.s3.key', $v('AWS_ACCESS_KEY_ID'));
        Config::set('filesystems.disks.s3.secret', $v('AWS_SECRET_ACCESS_KEY'));
        Config::set('filesystems.disks.s3.region', $v('AWS_DEFAULT_REGION'));
        Config::set('filesystems.disks.s3.bucket', $v('AWS_BUCKET'));
        Config::set('filesystems.disks.s3.endpoint', $v('AWS_ENDPOINT'));
        Config::set('filesystems.disks.s3.file_load_base', $v('AWS_FILE_LOAD_BASE'));
        $url = $v('AWS_URL') ?: $v('AWS_FILE_LOAD_BASE');
        Config::set('filesystems.disks.s3.url', $url ? rtrim($url, '/') : null);
        Config::set('filesystems.disks.s3.use_path_style_endpoint',
            filter_var($v('AWS_USE_PATH_STYLE_ENDPOINT'), FILTER_VALIDATE_BOOLEAN));
        \Illuminate\Support\Facades\Storage::forgetDisk('s3');

        // App / JWT lifetime (JWT_SECRET itself is never dashboard-managed)
        Config::set('jwt.ttl', (int) $v('JWT_TTL'));
        Config::set('app.name', $v('APP_NAME'));
        Config::set('app.url', $v('APP_URL'));
        Config::set('app.frontend_url', $v('FRONTEND_URL'));
        Config::set('app.dashboard_url', $v('DASHBOARD_URL'));
        Config::set('app.contact_email', $v('CONTACT_EMAIL'));
        Config::set('app.allowed_origins', $v('ALLOWED_ORIGINS') ?? '');

        // CORS: config-file origins (incl. ALLOWED_ORIGINS env) merged
        // with dashboard origins. Exact origins only — never '*', and
        // supports_credentials stays false (Bearer-token auth).
        if (Config::get('cors.base_allowed_origins') === null) {
            Config::set('cors.base_allowed_origins', Config::get('cors.allowed_origins', []));
        }
        $dashboardOrigins = self::parseOrigins((string) ($v('ALLOWED_ORIGINS') ?? ''));
        // Only dashboard-sourced origins are added on top of the base
        // (env origins are already in the base via config/cors.php);
        // adding the effective list again is harmless after de-dupe and
        // keeps clear-in-same-request correct.
        $merged = array_values(array_unique(array_filter(
            array_map(fn ($o) => rtrim(trim((string) $o), '/'),
                array_merge(Config::get('cors.base_allowed_origins', []), $dashboardOrigins)),
            fn ($o) => $o !== '' && $o !== '*'
        )));
        Config::set('cors.allowed_origins', $merged);
    }

    /** @return string[] validated origins from a comma-separated list */
    public static function parseOrigins(string $raw): array
    {
        return array_values(array_filter(array_map(
            fn ($o) => rtrim(trim($o), '/'),
            explode(',', $raw)
        )));
    }

    public static function isValidOrigin(string $origin): bool
    {
        if ($origin === '' || str_contains($origin, '*')) {
            return false;
        }
        $parts = parse_url($origin);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host'])) {
            return false;
        }
        // Origin = scheme://host[:port] only: no path/query/fragment/userinfo.
        if (!empty($parts['user']) || !empty($parts['pass'])
            || !empty($parts['query']) || !empty($parts['fragment'])) {
            return false;
        }
        $path = $parts['path'] ?? '';
        return $path === '' || $path === '/';
    }

    /**
     * Validate + normalize one incoming value.
     * Returns [normalizedValue, errorMessage|null].
     */
    public function validateValue(string $key, $value): array
    {
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        if (!is_string($value) && !is_numeric($value)) {
            return [null, "$key must be a string."];
        }
        $value = trim((string) $value);
        if (strlen($value) > 2000) {
            return [null, "$key is too long."];
        }

        $url = function () use ($key, $value) {
            $parts = parse_url($value);
            if (!filter_var($value, FILTER_VALIDATE_URL)
                || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
                return [null, "$key must be a valid http(s) URL."];
            }
            return [rtrim($value, '/'), null];
        };

        switch ($key) {
            case 'STRIPE_MODE':
                $value = strtolower($value);
                return in_array($value, ['test', 'live'], true)
                    ? [$value, null] : [null, 'STRIPE_MODE must be "test" or "live".'];
            case 'STRIPE_PUBLISHABLE_KEY':
                return preg_match('/^pk_(test|live)_[A-Za-z0-9]+$/', $value)
                    ? [$value, null] : [null, 'STRIPE_PUBLISHABLE_KEY must start with pk_test_ or pk_live_.'];
            case 'STRIPE_SECRET':
                return preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/', $value)
                    ? [$value, null] : [null, 'STRIPE_SECRET must start with sk_test_ or sk_live_.'];
            case 'STRIPE_WEBHOOK_SECRET':
                return preg_match('/^whsec_[A-Za-z0-9]+$/', $value)
                    ? [$value, null] : [null, 'STRIPE_WEBHOOK_SECRET must start with whsec_.'];
            case 'GOOGLE_CLIENT_ID':
                return preg_match('/^[A-Za-z0-9\-_]+\.apps\.googleusercontent\.com$/', $value)
                    ? [$value, null] : [null, 'GOOGLE_CLIENT_ID must end with .apps.googleusercontent.com.'];
            case 'MAIL_MAILER':
                $value = strtolower($value);
                return in_array($value, ['smtp', 'log', 'array', 'sendmail', 'ses', 'postmark', 'resend', 'failover', 'roundrobin'], true)
                    ? [$value, null] : [null, 'MAIL_MAILER is not a supported mailer.'];
            case 'MAIL_HOST':
                return preg_match('/^[A-Za-z0-9.\-]+$/', $value)
                    ? [$value, null] : [null, 'MAIL_HOST must be a valid hostname.'];
            case 'MAIL_PORT':
                return ctype_digit($value) && (int) $value >= 1 && (int) $value <= 65535
                    ? [(string) (int) $value, null] : [null, 'MAIL_PORT must be between 1 and 65535.'];
            case 'MAIL_ENCRYPTION':
                $value = strtolower($value);
                return in_array($value, ['tls', 'ssl', 'null'], true)
                    ? [$value, null] : [null, 'MAIL_ENCRYPTION must be tls, ssl or null.'];
            case 'MAIL_FROM_ADDRESS':
            case 'CONTACT_EMAIL':
                return filter_var($value, FILTER_VALIDATE_EMAIL)
                    ? [$value, null] : [null, "$key must be a valid email address."];
            case 'AWS_DEFAULT_REGION':
                return preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $value)
                    ? [$value, null] : [null, 'AWS_DEFAULT_REGION must look like us-east-1.'];
            case 'AWS_BUCKET':
                return preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $value)
                    ? [$value, null] : [null, 'AWS_BUCKET is not a valid bucket name.'];
            case 'AWS_URL':
            case 'AWS_ENDPOINT':
            case 'AWS_FILE_LOAD_BASE':
            case 'APP_URL':
            case 'FRONTEND_URL':
            case 'DASHBOARD_URL':
                return $url();
            case 'AWS_USE_PATH_STYLE_ENDPOINT':
                $lower = strtolower($value);
                if (in_array($lower, ['true', '1', 'yes'], true)) {
                    return ['true', null];
                }
                if (in_array($lower, ['false', '0', 'no'], true)) {
                    return ['false', null];
                }
                return [null, 'AWS_USE_PATH_STYLE_ENDPOINT must be true or false.'];
            case 'JWT_TTL':
                return ctype_digit($value) && (int) $value >= 5 && (int) $value <= 10080
                    ? [(string) (int) $value, null]
                    : [null, 'JWT_TTL must be an integer between 5 and 10080 minutes.'];
            case 'ALLOWED_ORIGINS':
                $origins = self::parseOrigins($value);
                if ($origins === []) {
                    return [null, 'ALLOWED_ORIGINS must list at least one origin (use clear to remove).'];
                }
                foreach ($origins as $origin) {
                    if (!self::isValidOrigin($origin)) {
                        return [null, "ALLOWED_ORIGINS contains an invalid origin: $origin (exact http(s) origins only, no wildcard)."];
                    }
                }
                return [implode(',', array_values(array_unique($origins))), null];
            case 'APP_NAME':
            case 'MAIL_FROM_NAME':
                return strlen($value) <= 255 ? [$value, null] : [null, "$key is too long."];
            default:
                // MAIL_USERNAME, MAIL_PASSWORD, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY
                return strlen($value) <= 2000 ? [$value, null] : [null, "$key is too long."];
        }
    }

    /**
     * Validate a whole update request without writing anything.
     *
     * @param array $settings key => raw value (empty/null = unchanged)
     * @param array $clear    list of keys to remove
     * @return array{errors: array<string,string>, set: array<string,string>, clear: string[], sensitive: bool}
     */
    public function validateUpdate(array $settings, array $clear): array
    {
        $errors = [];
        $set = [];

        foreach ($settings as $key => $value) {
            $key = (string) $key;
            if (!SystemSetting::isAllowed($key)) {
                $errors[$key] = "Setting not allowed: $key";
                continue;
            }
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue; // empty = unchanged
            }
            [$normalized, $error] = $this->validateValue($key, $value);
            if ($error) {
                $errors[$key] = $error;
            } else {
                $set[$key] = $normalized;
            }
        }

        $clearKeys = [];
        foreach ($clear as $key) {
            $key = (string) $key;
            if (!SystemSetting::isAllowed($key)) {
                $errors[$key] = "Setting not allowed: $key";
                continue;
            }
            if (isset($set[$key])) {
                $errors[$key] = "$key cannot be both set and cleared.";
                continue;
            }
            $clearKeys[] = $key;
        }
        $clearKeys = array_values(array_unique($clearKeys));

        // Stripe mode/key-prefix consistency on the FINAL effective state,
        // so mode + keys must be switched together, never half-switched.
        if ($errors === []) {
            $dashboard = $this->dashboardValues();
            foreach ($clearKeys as $key) {
                unset($dashboard[$key]);
            }
            foreach ($set as $key => $value) {
                $dashboard[$key] = $value;
            }
            $mode = $this->stripeMode($dashboard);
            $eff = $this->effective($dashboard);
            foreach (['STRIPE_PUBLISHABLE_KEY' => 'pk_', 'STRIPE_SECRET' => 'sk_'] as $key => $prefix) {
                $value = $eff[$key]['value'] ?? null;
                if ($value && preg_match('/^' . $prefix . '(test|live)_/', $value, $m)
                    && $m[1] !== $mode) {
                    $errors[$key] = "$key is a {$m[1]} key but STRIPE_MODE is $mode. Update the mode and keys together.";
                }
            }
        }

        $sensitive = false;
        foreach (array_merge(array_keys($set), $clearKeys) as $key) {
            if (SystemSetting::isSensitive($key)) {
                $sensitive = true;
                break;
            }
        }

        return ['errors' => $errors, 'set' => $set, 'clear' => $clearKeys, 'sensitive' => $sensitive];
    }

    /** Step-up check: admin must re-enter their own password. */
    public function verifyAdminPassword(?Admin $admin, $password): bool
    {
        return $admin !== null && is_string($password) && $password !== ''
            && Hash::check($password, $admin->password);
    }

    /**
     * Persist a validated update + audit rows (no values in audit),
     * then re-apply runtime config and drop origin cache.
     */
    public function applyUpdate(Admin $admin, array $set, array $clear): void
    {
        DB::transaction(function () use ($admin, $set, $clear) {
            foreach ($set as $key => $value) {
                SystemSetting::setValue($key, $value);
                $this->audit($admin, $key, 'set');
            }
            foreach ($clear as $key) {
                if (SystemSetting::deleteValue($key)) {
                    $this->audit($admin, $key, 'clear');
                }
            }
        });
        Cache::forget('allowed_origins_list');
        $this->apply();
    }

    private function audit(Admin $admin, string $key, string $action): void
    {
        try {
            if (Schema::hasTable('system_setting_audits')) {
                SystemSettingAudit::create([
                    'admin_id' => $admin->id,
                    'key' => $key,
                    'action' => $action,
                ]);
            }
        } catch (\Throwable $e) {
            // Audit must never block a settings save; log and continue.
            \Log::error('System setting audit failed: ' . $e->getMessage());
        }
    }

    /** GET payload: status + settings (secrets masked) + recent audit. */
    public function payload(): array
    {
        $eff = $this->effective();
        // STRIPE_MODE always has an effective value (derived from the
        // key prefix when not explicitly set): show it as a default so
        // the dashboard select is never blank.
        if ($eff['STRIPE_MODE']['value'] === null) {
            $eff['STRIPE_MODE'] = ['value' => $this->stripeMode(), 'source' => 'default'];
        }
        $settings = [];
        foreach (SystemSetting::ALLOWED_KEYS as $key) {
            $value = $eff[$key]['value'];
            $isSecret = SystemSetting::isSecret($key);
            $settings[$key] = [
                'value' => $isSecret ? null : $value,
                'is_set' => $value !== null && $value !== '',
                'is_secret' => $isSecret,
                'source' => $eff[$key]['source'],
                'masked' => $isSecret ? SystemSetting::masked($value) : null,
            ];
        }

        return [
            'status' => $this->status($eff),
            'settings' => $settings,
            'audit' => $this->recentAudit(),
        ];
    }

    public function status(?array $eff = null): array
    {
        $eff ??= $this->effective();

        $dbConnected = false;
        try {
            DB::connection()->getPdo();
            $dbConnected = true;
        } catch (\Throwable $e) {
            $dbConnected = false;
        }

        $pending = null;
        try {
            $migrator = app('migrator');
            if ($migrator->repositoryExists()) {
                $files = $migrator->getMigrationFiles(database_path('migrations'));
                $ran = $migrator->getRepository()->getRan();
                $pending = count(array_diff(array_keys($files), $ran));
            }
        } catch (\Throwable $e) {
            $pending = null;
        }

        $mailer = $eff['MAIL_MAILER']['value'];
        $mailConfigured = in_array($mailer, ['smtp', 'sendmail', 'ses', 'postmark', 'resend'], true)
            && !empty($eff['MAIL_FROM_ADDRESS']['value'])
            && ($mailer !== 'smtp' || !empty($eff['MAIL_HOST']['value']));

        $s3Configured = !empty($eff['AWS_BUCKET']['value'])
            && !empty($eff['AWS_ACCESS_KEY_ID']['value'])
            && !empty($eff['AWS_SECRET_ACCESS_KEY']['value'])
            && !empty($eff['AWS_DEFAULT_REGION']['value']);

        return [
            'app_env' => (string) config('app.env'),
            'app_debug' => (bool) config('app.debug'),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'db_connected' => $dbConnected,
            'db_driver' => (string) config('database.default'),
            'pending_migrations' => $pending,
            // Booleans only — the key/secret themselves are never exposed.
            'app_key_set' => !empty(config('app.key')),
            'jwt_secret_set' => !empty(config('jwt.secret')),
            'stripe_mode_effective' => $this->stripeMode(),
            'mail_configured' => $mailConfigured,
            's3_configured' => $s3Configured,
        ];
    }

    public function recentAudit(int $limit = 20): array
    {
        try {
            if (!Schema::hasTable('system_setting_audits')) {
                return [];
            }
            return SystemSettingAudit::with('admin:id,email')
                ->latest('id')->limit($limit)->get()
                ->map(fn ($row) => [
                    'key' => $row->key,
                    'action' => $row->action,
                    'admin_email' => $row->admin?->email,
                    'created_at' => $row->created_at?->toIso8601String(),
                ])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Public, publishable-only config for portal/dashboard bootstrap. */
    public function publicConfig(): array
    {
        $eff = $this->effective();
        return [
            'site_name' => $eff['APP_NAME']['value'],
            'site_url' => $eff['FRONTEND_URL']['value'],
            'portal_url' => $eff['FRONTEND_URL']['value'],
            'dashboard_url' => $eff['DASHBOARD_URL']['value'],
            'contact_email' => $eff['CONTACT_EMAIL']['value'],
            'stripe_publishable_key' => $eff['STRIPE_PUBLISHABLE_KEY']['value'],
            'google_client_id' => $eff['GOOGLE_CLIENT_ID']['value'],
        ];
    }
}
