<?php

namespace App\Http\Controllers\Api\SystemSettings;

use App\Http\Controllers\Controller;
use App\Mail\MustafizNotificationMail;
use App\Services\SystemSettingsManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Admin dashboard Settings API + public bootstrap config.
 *
 * The .env file is never read for writing or written here; dashboard
 * values live in system_settings (secrets encrypted at rest) and take
 * precedence over .env at boot. DB_*, APP_KEY, JWT_SECRET and APP_DEBUG
 * are not allowlisted and are rejected with 422.
 */
class SystemSettingController extends Controller
{
    public function __construct(private SystemSettingsManager $settings)
    {
    }

    /** GET /api/admin/system-settings */
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => $this->settings->payload(),
        ]);
    }

    /**
     * PUT /api/admin/system-settings
     * Body: {settings: {KEY: value}, clear: [KEY], admin_password}
     * Empty string / null value = unchanged; clear[] removes the
     * dashboard value (falls back to .env/default). Sensitive keys
     * (secrets, STRIPE_MODE, ALLOWED_ORIGINS, JWT_TTL) require step-up
     * admin-password confirmation.
     */
    public function update(Request $request)
    {
        $settings = $request->input('settings', []);
        $clear = $request->input('clear', []);
        if (!is_array($settings) || !is_array($clear)) {
            return $this->validationError(['settings' => 'settings must be an object and clear an array.']);
        }

        $result = $this->settings->validateUpdate($settings, $clear);
        if ($result['errors'] !== []) {
            return $this->validationError($result['errors']);
        }

        $admin = Auth::guard('admin')->user();
        if ($result['sensitive']
            && !$this->settings->verifyAdminPassword($admin, $request->input('admin_password'))) {
            return response()->json([
                'success' => false,
                'message' => 'Admin password confirmation is required to change sensitive settings.',
            ], 403);
        }

        $this->settings->applyUpdate($admin, $result['set'], $result['clear']);

        return response()->json([
            'success' => true,
            'message' => 'System settings saved successfully!',
            'data' => $this->settings->payload(),
        ]);
    }

    /**
     * POST /api/admin/system-settings/test  {type: mail|stripe|s3, admin_password}
     * Step-up always required. Read-only checks; error messages are
     * sanitized so no secret or internal detail leaks.
     */
    public function test(Request $request)
    {
        $type = $request->input('type');
        if (!in_array($type, ['mail', 'stripe', 's3'], true)) {
            return $this->validationError(['type' => 'type must be one of mail, stripe, s3.']);
        }

        $admin = Auth::guard('admin')->user();
        if (!$this->settings->verifyAdminPassword($admin, $request->input('admin_password'))) {
            return response()->json([
                'success' => false,
                'message' => 'Admin password confirmation is required to run connection tests.',
            ], 403);
        }

        // Dashboard values are already in runtime config: applied at
        // boot for this request and re-applied after every update.
        return match ($type) {
            'mail' => $this->testMail($admin),
            'stripe' => $this->testStripe(),
            's3' => $this->testS3(),
        };
    }

    private function testMail($admin)
    {
        try {
            Mail::to($admin->email)->send(new MustafizNotificationMail(
                'System settings test email',
                'Test email',
                ['This is a test email from the Mustafiz Foundation admin dashboard settings. If you received it, outgoing mail is working.'],
                $admin->name ?: 'Admin',
            ));
            return response()->json([
                'success' => true,
                'message' => 'Test email sent to your admin email address.',
            ]);
        } catch (\Throwable $e) {
            \Log::error('System settings mail test failed', ['exception' => get_class($e)]);
            return response()->json([
                'success' => false,
                'message' => 'Test email could not be sent. Check the mail host, port, encryption and credentials.',
            ]);
        }
    }

    private function testStripe()
    {
        $secret = $this->settings->effectiveValue('STRIPE_SECRET');
        if (!$secret) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe secret key is not configured.',
            ]);
        }
        try {
            // Read-only balance retrieve; Http facade so tests mock it
            // and no real request leaves the machine there.
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(10)
                ->get('https://api.stripe.com/v1/balance');
            if ($response->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Stripe connection OK (' . $this->settings->stripeMode() . ' mode).',
                ]);
            }
            return response()->json([
                'success' => false,
                'message' => 'Stripe rejected the secret key (HTTP ' . $response->status() . '). Check the key and mode.',
            ]);
        } catch (\Throwable $e) {
            \Log::error('System settings Stripe test failed', ['exception' => get_class($e)]);
            return response()->json([
                'success' => false,
                'message' => 'Could not reach Stripe. Check the secret key and server network.',
            ]);
        }
    }

    private function testS3()
    {
        $bucket = $this->settings->effectiveValue('AWS_BUCKET');
        if (!$bucket || !$this->settings->effectiveValue('AWS_ACCESS_KEY_ID')
            || !$this->settings->effectiveValue('AWS_SECRET_ACCESS_KEY')) {
            return response()->json([
                'success' => false,
                'message' => 'S3 bucket and credentials are not fully configured.',
            ]);
        }
        try {
            // Read-only list of the bucket root.
            Storage::disk('s3')->files('');
            return response()->json([
                'success' => true,
                'message' => 'S3 connection OK.',
            ]);
        } catch (\Throwable $e) {
            \Log::error('System settings S3 test failed', ['exception' => get_class($e)]);
            return response()->json([
                'success' => false,
                'message' => 'S3 connection failed. Check bucket, region, endpoint and credentials.',
            ]);
        }
    }

    /**
     * Legacy POST /api/admin/system-setting (backward compat).
     * Body: [{key, value}, ...] plus optional admin_password.
     * Same allowlist/validation/step-up as the new PUT endpoint, so it
     * cannot be used to bypass the password confirmation.
     */
    public function storeOrUpdate(Request $request)
    {
        $payload = $request->all();
        $password = $payload['admin_password'] ?? null;
        unset($payload['admin_password']);

        $settings = [];
        foreach (array_values($payload) as $item) {
            if (!is_array($item) || !isset($item['key']) || !is_string($item['key'])) {
                return $this->validationError(['settings' => 'Each setting must be an object with a key.']);
            }
            $settings[$item['key']] = $item['value'] ?? null;
        }

        $result = $this->settings->validateUpdate($settings, []);
        if ($result['errors'] !== []) {
            return $this->validationError($result['errors']);
        }

        $admin = Auth::guard('admin')->user();
        if ($result['sensitive']
            && !$this->settings->verifyAdminPassword($admin, $password)) {
            return response()->json([
                'success' => false,
                'message' => 'Admin password confirmation is required to change sensitive settings.',
            ], 403);
        }

        $this->settings->applyUpdate($admin, $result['set'], []);

        return response()->json([
            'success' => true,
            'message' => 'System settings saved successfully!',
        ], 200);
    }

    /** GET /api/public-config — publishable values only, never secrets. */
    public function publicConfig()
    {
        return response()->json([
            'success' => true,
            'data' => $this->settings->publicConfig(),
        ]);
    }

    private function validationError(array $errors)
    {
        return response()->json([
            'success' => false,
            'message' => 'Validation failed.',
            'errors' => collect($errors)->map(fn ($m) => [$m])->all(),
        ], 422);
    }
}
