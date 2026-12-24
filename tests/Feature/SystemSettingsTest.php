<?php

namespace Tests\Feature;

use App\Mail\MustafizNotificationMail;
use App\Models\Admin;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Dashboard Settings API (system-settings + public-config).
 * SQLite in-memory, dummy env, mail/Stripe/S3 faked or mocked —
 * no live or external requests.
 */
class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'adminpassword123';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['jwt.secret' => 'test-jwt-secret-for-settings-tests-0123456789']);
        \Stripe\Stripe::$apiBase = 'http://127.0.0.1:9';
    }

    private function makeAdmin(): Admin
    {
        return Admin::create([
            'name' => 'Admin',
            'email' => 'admin' . uniqid() . '@mustafiz.org',
            'password' => Hash::make(self::ADMIN_PASSWORD),
        ]);
    }

    private function makeUser(): User
    {
        $user = new User([
            'name' => 'Test User',
            'email' => 'user' . uniqid() . '@mustafiz.org',
            'password' => Hash::make('password123'),
            'active_profile' => 'JobSeeker',
        ]);
        $user->email_verified_at = now();
        $user->save();
        return $user;
    }

    public function withHeader($name, $value)
    {
        // Shared test app: forget cached guards/tokens between requests
        // (same approach as DeepAuditTest).
        $this->flushHeaders();
        if (isset($this->app)) {
            $this->app['auth']->forgetGuards();
            $this->app['tymon.jwt']->unsetToken();
            if (strtolower((string) $name) === 'authorization'
                && str_starts_with((string) $value, 'Bearer ')) {
                try {
                    $this->app['tymon.jwt']->setToken(substr((string) $value, 7));
                } catch (\Throwable $e) {
                }
            }
        }
        return parent::withHeader($name, $value);
    }

    private function as($model)
    {
        return $this->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($model));
    }

    private function anon()
    {
        $this->flushHeaders();
        if (isset($this->app)) {
            $this->app['auth']->forgetGuards();
            $this->app['tymon.jwt']->unsetToken();
        }
        return $this;
    }

    /** Payload inside the established API envelope: data.data.* */
    private function payload($response): array
    {
        return $response->json('data.data');
    }

    public function test_non_admin_cannot_access_settings(): void
    {
        $user = $this->makeUser();
        $this->anon()->getJson('/api/admin/system-settings')->assertStatus(401);
        $this->anon()->putJson('/api/admin/system-settings', ['settings' => ['APP_NAME' => 'X']])
            ->assertStatus(401);
        $this->anon()->postJson('/api/admin/system-settings/test', ['type' => 'mail'])
            ->assertStatus(401);
        $this->as($user)->getJson('/api/admin/system-settings')->assertStatus(401);
        $this->as($user)->putJson('/api/admin/system-settings', ['settings' => ['APP_NAME' => 'X']])
            ->assertStatus(401);
        $this->as($user)->postJson('/api/admin/system-settings/test',
            ['type' => 'mail', 'admin_password' => 'password123'])->assertStatus(401);
    }

    public function test_get_shape_status_and_masked_secrets(): void
    {
        $admin = $this->makeAdmin();
        $secret = 'sk_test_1234567890abcdWXYZ';
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'test', 'STRIPE_SECRET' => $secret],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);

        $res = $this->as($admin)->getJson('/api/admin/system-settings')->assertStatus(200);
        $data = $this->payload($res);

        foreach (['app_env', 'app_debug', 'php_version', 'laravel_version', 'db_connected',
                  'db_driver', 'pending_migrations', 'app_key_set', 'jwt_secret_set',
                  'stripe_mode_effective', 'mail_configured', 's3_configured'] as $key) {
            $this->assertArrayHasKey($key, $data['status'], $key);
        }
        $this->assertTrue($data['status']['db_connected']);
        $this->assertIsBool($data['status']['app_debug']);
        $this->assertIsBool($data['status']['app_key_set']);
        $this->assertTrue($data['status']['jwt_secret_set']);
        $this->assertSame(0, $data['status']['pending_migrations']);
        $this->assertSame('test', $data['status']['stripe_mode_effective']);

        $this->assertCount(count(SystemSetting::ALLOWED_KEYS), $data['settings']);
        foreach ($data['settings'] as $key => $setting) {
            $this->assertArrayHasKey('value', $setting, $key);
            $this->assertArrayHasKey('is_set', $setting, $key);
            $this->assertArrayHasKey('is_secret', $setting, $key);
            $this->assertContains($setting['source'], ['dashboard', 'env', 'default', 'unset'], $key);
            if ($setting['is_secret']) {
                $this->assertNull($setting['value'], "$key must never return its value");
            }
        }
        $stripe = $data['settings']['STRIPE_SECRET'];
        $this->assertTrue($stripe['is_set']);
        $this->assertSame('dashboard', $stripe['source']);
        $this->assertSame('••••WXYZ', $stripe['masked']);
        $this->assertStringNotContainsString($secret, $res->getContent());
        $this->assertIsArray($data['audit']);
    }

    public function test_secret_encrypted_at_rest_and_step_up_required(): void
    {
        $admin = $this->makeAdmin();
        $secret = 'sk_test_encryptedatrest1234';

        // No password / wrong password: 403 and nothing written.
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'test', 'STRIPE_SECRET' => $secret],
        ])->assertStatus(403);
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'test', 'STRIPE_SECRET' => $secret],
            'admin_password' => 'wrong-password',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('system_settings', ['key' => 'STRIPE_SECRET']);

        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'test', 'STRIPE_SECRET' => $secret],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);

        $raw = DB::table('system_settings')->where('key', 'STRIPE_SECRET')->value('value');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, (string) $raw);
        $this->assertSame($secret, SystemSetting::getValue('STRIPE_SECRET'));
        $this->assertSame($secret, config('services.stripe.secret'));
    }

    public function test_non_sensitive_update_needs_no_password_empty_unchanged_and_clear(): void
    {
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['APP_NAME' => 'Mustafiz Foundation', 'CONTACT_EMAIL' => 'hello@mustafiz.org'],
        ])->assertStatus(200);
        $data = $this->payload($res);
        $this->assertSame('Mustafiz Foundation', $data['settings']['APP_NAME']['value']);
        $this->assertSame('dashboard', $data['settings']['APP_NAME']['source']);
        $this->assertSame('Mustafiz Foundation', config('app.name'));
        $this->assertSame('hello@mustafiz.org', config('app.contact_email'));

        // Empty string / null = unchanged.
        $res = $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['APP_NAME' => '', 'CONTACT_EMAIL' => null],
        ])->assertStatus(200);
        $this->assertSame('Mustafiz Foundation', $this->payload($res)['settings']['APP_NAME']['value']);

        // Clear removes the dashboard value (falls back to env/default).
        $res = $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [], 'clear' => ['APP_NAME'],
        ])->assertStatus(200);
        $this->assertNotSame('dashboard', $this->payload($res)['settings']['APP_NAME']['source']);
        $this->assertDatabaseMissing('system_settings', ['key' => 'APP_NAME']);
    }

    public function test_clearing_sensitive_key_requires_step_up(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['JWT_TTL' => '120'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);
        $this->assertSame(120, config('jwt.ttl'));

        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [], 'clear' => ['JWT_TTL'],
        ])->assertStatus(403);
        $this->assertDatabaseHas('system_settings', ['key' => 'JWT_TTL']);

        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [], 'clear' => ['JWT_TTL'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);
        $this->assertDatabaseMissing('system_settings', ['key' => 'JWT_TTL']);
    }

    public function test_forbidden_keys_rejected_422(): void
    {
        $admin = $this->makeAdmin();
        foreach (['JWT_SECRET', 'APP_KEY', 'APP_DEBUG', 'DB_HOST', 'DB_PASSWORD',
                  'DB_DATABASE', 'GOOGLE_CLIENT_SECRET', 'app.debug'] as $key) {
            $this->as($admin)->putJson('/api/admin/system-settings', [
                'settings' => [$key => 'pwned'],
                'admin_password' => self::ADMIN_PASSWORD,
            ])->assertStatus(422, $key);
            $this->assertDatabaseMissing('system_settings', ['key' => $key]);
        }
        // Mixed batch: nothing written when one key is forbidden.
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['APP_NAME' => 'Should Not Save', 'JWT_SECRET' => 'pwned'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(422);
        $this->assertDatabaseMissing('system_settings', ['key' => 'APP_NAME']);
    }

    public function test_validation_rejects_bad_values(): void
    {
        $admin = $this->makeAdmin();
        $bad = [
            'STRIPE_MODE' => 'production',
            'STRIPE_PUBLISHABLE_KEY' => 'pk_foo_123',
            'STRIPE_SECRET' => 'not-a-stripe-key',
            'STRIPE_WEBHOOK_SECRET' => 'whsec',
            'GOOGLE_CLIENT_ID' => '12345.example.com',
            'APP_URL' => 'not-a-url',
            'FRONTEND_URL' => 'ftp://example.org',
            'ALLOWED_ORIGINS' => '*',
            'ALLOWED_ORIGINS_PATH' => null, // placeholder removed below
            'MAIL_PORT' => '70000',
            'MAIL_ENCRYPTION' => 'starttls',
            'MAIL_FROM_ADDRESS' => 'not-an-email',
            'CONTACT_EMAIL' => 'also-not-an-email',
            'JWT_TTL' => '1',
            'AWS_DEFAULT_REGION' => 'nowhere',
            'AWS_BUCKET' => 'Invalid_Bucket!',
        ];
        unset($bad['ALLOWED_ORIGINS_PATH']);
        foreach ($bad as $key => $value) {
            $this->as($admin)->putJson('/api/admin/system-settings', [
                'settings' => [$key => $value],
                'admin_password' => self::ADMIN_PASSWORD,
            ])->assertStatus(422, "$key=$value");
        }
        foreach (['https://example.org/path', 'https://*.example.org', 'example.org'] as $origin) {
            $this->as($admin)->putJson('/api/admin/system-settings', [
                'settings' => ['ALLOWED_ORIGINS' => $origin],
                'admin_password' => self::ADMIN_PASSWORD,
            ])->assertStatus(422, $origin);
        }
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['JWT_TTL' => '99999'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(422);
        // Stripe mode/key mismatch must be switched together.
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'live', 'STRIPE_PUBLISHABLE_KEY' => 'pk_test_1234567890'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(422);
    }

    public function test_runtime_overrides_stripe_google_jwt_origins(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [
                'STRIPE_MODE' => 'test',
                'STRIPE_PUBLISHABLE_KEY' => 'pk_test_override123456',
                'STRIPE_SECRET' => 'sk_test_override123456',
                'STRIPE_WEBHOOK_SECRET' => 'whsec_override123456',
                'GOOGLE_CLIENT_ID' => '1234567890-abcdef.apps.googleusercontent.com',
                'JWT_TTL' => '180',
                'ALLOWED_ORIGINS' => 'https://partner.example.org, https://second.example.org/',
                'FRONTEND_URL' => 'https://portal.example.org',
                'DASHBOARD_URL' => 'https://admin.example.org',
            ],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);

        $this->assertSame('test', config('services.stripe.mode'));
        $this->assertSame('pk_test_override123456', config('services.stripe.publishable'));
        $this->assertSame('sk_test_override123456', config('services.stripe.secret'));
        $this->assertSame('whsec_override123456', config('services.stripe.webhook_secret'));
        $this->assertSame('1234567890-abcdef.apps.googleusercontent.com', config('services.google.client_id'));
        $this->assertSame(180, config('jwt.ttl'));
        $this->assertSame('https://portal.example.org', config('app.frontend_url'));
        $this->assertContains('https://partner.example.org', config('cors.allowed_origins'));
        $this->assertContains('https://second.example.org', config('cors.allowed_origins'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $this->assertContains('https://partner.example.org',
            \App\Http\Middleware\WhitelistOriginMiddleware::allowedOrigins());

        // Dashboard origin passes the whitelist; unknown origin blocked.
        $this->anon()->withHeader('Origin', 'https://partner.example.org')
            ->getJson('/api/public-config')->assertStatus(200);
        $this->anon()->withHeader('Origin', 'https://evil.example.org')
            ->getJson('/api/public-config')->assertStatus(403);
    }

    public function test_public_config_has_no_secrets(): void
    {
        $admin = $this->makeAdmin();
        $secret = 'sk_test_publicconfigsecret99';
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [
                'STRIPE_MODE' => 'test',
                'STRIPE_PUBLISHABLE_KEY' => 'pk_test_public123456',
                'STRIPE_SECRET' => $secret,
                'STRIPE_WEBHOOK_SECRET' => 'whsec_publicsecret123',
                'GOOGLE_CLIENT_ID' => '999888777-xyz.apps.googleusercontent.com',
                'MAIL_PASSWORD' => 'mail-password-secret',
                'APP_NAME' => 'Mustafiz Foundation',
            ],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);

        $res = $this->anon()->getJson('/api/public-config')->assertStatus(200);
        $data = $this->payload($res);
        $this->assertSame(
            ['site_name', 'site_url', 'portal_url', 'dashboard_url', 'contact_email',
             'stripe_publishable_key', 'google_client_id'],
            array_keys($data)
        );
        $this->assertSame('Mustafiz Foundation', $data['site_name']);
        $this->assertSame('pk_test_public123456', $data['stripe_publishable_key']);
        $this->assertSame('999888777-xyz.apps.googleusercontent.com', $data['google_client_id']);
        foreach ([$secret, 'whsec_publicsecret123', 'mail-password-secret'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
    }

    public function test_audit_log_records_key_and_action_without_value(): void
    {
        $admin = $this->makeAdmin();
        $secret = 'sk_test_auditsecret12345';
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => ['STRIPE_MODE' => 'test', 'STRIPE_SECRET' => $secret, 'APP_NAME' => 'Audited'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [], 'clear' => ['APP_NAME'],
        ])->assertStatus(200);

        $this->assertFalse(Schema::hasColumn('system_setting_audits', 'value'));
        $this->assertDatabaseHas('system_setting_audits',
            ['admin_id' => $admin->id, 'key' => 'STRIPE_SECRET', 'action' => 'set']);
        $this->assertDatabaseHas('system_setting_audits',
            ['admin_id' => $admin->id, 'key' => 'APP_NAME', 'action' => 'clear']);
        $auditJson = json_encode(DB::table('system_setting_audits')->get());
        $this->assertStringNotContainsString($secret, $auditJson);

        $res = $this->as($admin)->getJson('/api/admin/system-settings')->assertStatus(200);
        $audit = $this->payload($res)['audit'];
        $this->assertNotEmpty($audit);
        $this->assertSame($admin->email, $audit[0]['admin_email']);
        $this->assertArrayHasKey('created_at', $audit[0]);
        $this->assertStringNotContainsString($secret, $res->getContent());
    }

    public function test_connection_tests_with_mocks(): void
    {
        $admin = $this->makeAdmin();
        $secret = 'sk_test_connectiontest123';
        $this->as($admin)->putJson('/api/admin/system-settings', [
            'settings' => [
                'STRIPE_MODE' => 'test',
                'STRIPE_SECRET' => $secret,
                'AWS_ACCESS_KEY_ID' => 'AKIATESTEXAMPLE123',
                'AWS_SECRET_ACCESS_KEY' => 'aws-secret-example-value',
                'AWS_BUCKET' => 'mustafiz-test-bucket',
                'AWS_DEFAULT_REGION' => 'us-east-1',
            ],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);

        // Step-up mandatory for tests.
        $this->as($admin)->postJson('/api/admin/system-settings/test', ['type' => 'mail'])
            ->assertStatus(403);
        $this->as($admin)->postJson('/api/admin/system-settings/test',
            ['type' => 'bogus', 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(422);

        // Mail: faked, sent to the admin's own email.
        $res = $this->as($admin)->postJson('/api/admin/system-settings/test',
            ['type' => 'mail', 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(200);
        $this->assertTrue($res->json('data.success'));
        Mail::assertSent(MustafizNotificationMail::class,
            fn ($mail) => $mail->hasTo($admin->email));

        // Stripe: Http mocked, read-only balance retrieve, no real request.
        Http::fake(['api.stripe.com/*' => Http::sequence()
            ->push(['object' => 'balance'], 200)
            ->push(['error' => ['message' => 'bad key']], 401)]);
        $res = $this->as($admin)->postJson('/api/admin/system-settings/test',
            ['type' => 'stripe', 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(200);
        $this->assertTrue($res->json('data.success'));
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/balance'
            && $request->hasHeader('Authorization', 'Bearer ' . $secret));
        $this->assertStringNotContainsString($secret, $res->getContent());

        $res = $this->as($admin)->postJson('/api/admin/system-settings/test',
            ['type' => 'stripe', 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(200);
        $this->assertFalse($res->json('data.success'));
        $this->assertStringNotContainsString($secret, $res->getContent());

        // S3: faked disk, read-only list.
        Storage::fake('s3');
        $res = $this->as($admin)->postJson('/api/admin/system-settings/test',
            ['type' => 's3', 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(200);
        $this->assertTrue($res->json('data.success'));
        $this->assertStringNotContainsString('aws-secret-example-value', $res->getContent());
    }

    public function test_legacy_endpoint_same_rules(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'MAIL_HOST', 'value' => 'smtp.example.org'],
        ])->assertStatus(200);
        $this->assertSame('smtp.example.org', SystemSetting::getValue('MAIL_HOST'));

        // Sensitive via legacy route without step-up: no bypass.
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'AWS_SECRET_ACCESS_KEY', 'value' => 'aws-secret-legacy'],
        ])->assertStatus(403);
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'AWS_SECRET_ACCESS_KEY', 'value' => 'aws-secret-legacy'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(200);
        $raw = DB::table('system_settings')->where('key', 'AWS_SECRET_ACCESS_KEY')->value('value');
        $this->assertNotSame('aws-secret-legacy', $raw);

        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'JWT_SECRET', 'value' => 'pwned'],
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertStatus(422);
    }
}
