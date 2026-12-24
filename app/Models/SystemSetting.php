<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SystemSetting extends Model
{
    protected $fillable = ['key', 'value'];

    /**
     * The ONLY keys that may be stored via the admin system-settings API
     * and loaded at boot. DB_*, APP_KEY, JWT_SECRET, APP_DEBUG (and any
     * other key) are never allowlisted: they stay .env-only, so the
     * dashboard can never override application secrets or debug mode.
     */
    public const ALLOWED_KEYS = [
        // Stripe / Google
        'STRIPE_MODE', 'STRIPE_PUBLISHABLE_KEY', 'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET',
        'GOOGLE_CLIENT_ID',
        // Mail
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD',
        'MAIL_ENCRYPTION', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME',
        // AWS / S3
        'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION',
        'AWS_BUCKET', 'AWS_URL', 'AWS_ENDPOINT', 'AWS_USE_PATH_STYLE_ENDPOINT',
        'AWS_FILE_LOAD_BASE',
        // App / auth behaviour
        'JWT_TTL', 'APP_NAME', 'APP_URL', 'FRONTEND_URL', 'DASHBOARD_URL',
        'CONTACT_EMAIL', 'ALLOWED_ORIGINS',
    ];

    /** Keys whose values are secrets: encrypted at rest, never returned. */
    public const SECRET_KEYS = [
        'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET', 'MAIL_PASSWORD',
        'AWS_SECRET_ACCESS_KEY', 'AWS_ACCESS_KEY_ID',
    ];

    /**
     * Keys that require step-up admin-password confirmation to set/clear:
     * every secret, mode/origins/token-lifetime switches, and every address
     * that decides where reset links, mail (with its password), files or
     * payments go.
     */
    public const SENSITIVE_KEYS = [
        'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET', 'MAIL_PASSWORD',
        'AWS_SECRET_ACCESS_KEY', 'AWS_ACCESS_KEY_ID',
        'STRIPE_MODE', 'ALLOWED_ORIGINS', 'JWT_TTL',
        'STRIPE_PUBLISHABLE_KEY', 'GOOGLE_CLIENT_ID',
        'APP_URL', 'FRONTEND_URL', 'DASHBOARD_URL', 'CONTACT_EMAIL',
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME',
        'MAIL_ENCRYPTION', 'MAIL_FROM_ADDRESS',
        'AWS_BUCKET', 'AWS_URL', 'AWS_ENDPOINT', 'AWS_FILE_LOAD_BASE',
    ];

    public static function isAllowed(string $key): bool
    {
        return in_array($key, self::ALLOWED_KEYS, true);
    }

    public static function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    public static function isSensitive(string $key): bool
    {
        return in_array($key, self::SENSITIVE_KEYS, true);
    }

    /** Masked hint for a secret value, e.g. "••••ab12" (last 4 only). */
    public static function masked(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return '••••' . substr($value, -4);
    }

    public static function encryptIfSecret(string $key, ?string $value): ?string
    {
        if ($value === null || $value === '' || !self::isSecret($key)) {
            return $value;
        }
        return Crypt::encryptString($value);
    }

    public static function decryptIfSecret(string $key, ?string $value): ?string
    {
        if ($value === null || $value === '' || !self::isSecret($key)) {
            return $value;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            // Legacy plaintext row written before encryption was added.
            return $value;
        }
    }

    public static function getValue($key, $default = null)
    {
        if (!self::isAllowed((string) $key)) {
            return $default;
        }
        $value = static::where('key', $key)->value('value');
        return $value === null ? $default : self::decryptIfSecret((string) $key, $value);
    }

    public static function setValue($key, $value)
    {
        if (!self::isAllowed((string) $key)) {
            return false;
        }
        return static::updateOrCreate(
            ['key' => $key],
            ['value' => self::encryptIfSecret((string) $key, $value === null ? null : (string) $value)]
        );
    }

    public static function deleteValue(string $key): bool
    {
        if (!self::isAllowed($key)) {
            return false;
        }
        return static::where('key', $key)->delete() > 0;
    }

    /** Allowlisted settings as key => decrypted value, for boot-time config. */
    public static function allowedSettings()
    {
        return static::whereIn('key', self::ALLOWED_KEYS)->get()
            ->mapWithKeys(fn ($row) => [$row->key => self::decryptIfSecret($row->key, $row->value)]);
    }
}
