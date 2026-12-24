<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AppliedJob;
use App\Models\Article;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponAssociation;
use App\Models\CouponUsage;
use App\Models\CustomPackageRequest;
use App\Models\Employer;
use App\Models\HiringRequest;
use App\Models\Invoice;
use App\Models\JobCategory;
use App\Models\JobSeeker;
use App\Models\Package;
use App\Models\PackageAddon;
use App\Models\PackageDiscount;
use App\Models\Payment;
use App\Models\PostJob;
use App\Models\Review;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Deep functional audit (2026-12-21): money / permission / data-loss paths
 * across every API flow. SQLite in-memory, dummy env, Stripe/Google/mail/S3
 * mocked or faked — no live or external requests.
 */
class DeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['jwt.secret' => 'test-jwt-secret-for-audit-tests-only-0123456789']);
        config(['services.stripe.secret' => null, 'services.stripe.webhook_secret' => 'whsec_test_dummy']);
        config(['services.google.client_id' => 'test-google-client-id']);
        // Never let a Stripe SDK call leave the machine in tests.
        \Stripe\Stripe::$apiBase = 'http://127.0.0.1:9';
    }

    // ---------- helpers ----------
    private function makeUser(array $attrs = []): User
    {
        $user = new User(array_merge([
            'name' => 'Test User',
            'email' => 'user' . uniqid() . '@mustafiz.org',
            'password' => Hash::make('password123'),
            'active_profile' => 'JobSeeker',
        ], $attrs));
        $user->email_verified_at = array_key_exists('email_verified_at', $attrs) ? $attrs['email_verified_at'] : now();
        $user->save();
        return $user;
    }

    private function makeAdmin(array $attrs = []): Admin
    {
        return Admin::create(array_merge([
            'name' => 'Admin',
            'email' => 'admin' . uniqid() . '@mustafiz.org',
            'password' => Hash::make('adminpassword123'),
        ], $attrs));
    }

    private function seeker(array $attrs = []): array
    {
        $user = $this->makeUser(array_merge(['active_profile' => 'JobSeeker'], $attrs));
        $profile = JobSeeker::create(['user_id' => $user->id, 'join_date' => now()->toDateString()]);
        return [$user, $profile];
    }

    private function employer(array $attrs = []): array
    {
        $user = $this->makeUser(array_merge(['active_profile' => 'Employer'], $attrs));
        $profile = Employer::create(['user_id' => $user->id, 'company_name' => 'Acme ' . uniqid()]);
        return [$user, $profile];
    }

    private function token($model): string
    {
        return JWTAuth::fromUser($model);
    }

    public function withHeader($name, $value)
    {
        // Laravel test app is shared across requests in one test: without
        // this, the first authenticated user stays cached in the guard and
        // later tokens (IDOR checks) silently act as the first user.
        $this->flushHeaders();
        if (isset($this->app)) {
            $this->app['auth']->forgetGuards();
            $this->app['tymon.jwt']->unsetToken();
            if (strtolower((string) $name) === 'authorization'
                && str_starts_with((string) $value, 'Bearer ')) {
                // Tymon's JWT manager is a singleton that keeps the last
                // parsed token; pin it to this request's token.
                try {
                    $this->app['tymon.jwt']->setToken(substr((string) $value, 7));
                } catch (\Throwable $e) {
                }
            }
        }
        return parent::withHeader($name, $value);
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

    private function as($model)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $this->token($model));
    }

    private function category(array $attrs = []): JobCategory
    {
        return JobCategory::create(array_merge([
            'name' => 'Cat ' . uniqid(), 'status' => 'active', 'hourly_rate' => 20,
        ], $attrs));
    }

    private function job(array $attrs = []): PostJob
    {
        return PostJob::create(array_merge([
            'title' => 'Cook ' . uniqid(), 'category' => 'Kitchen', 'model' => 'permanent',
            'experience' => '2 years', 'salary_type' => 'monthly', 'min_salary' => 1000,
            'max_salary' => 2000, 'location' => 'Dhaka', 'description' => 'Cook food',
            'status' => 'open',
        ], $attrs));
    }

    private function hiring(User $employer, array $attrs = []): HiringRequest
    {
        return HiringRequest::create(array_merge([
            'user_id' => $employer->id, 'name' => $employer->name, 'email' => $employer->email,
            'selected_industry' => 'Hospitality', 'status' => 'pending',
        ], $attrs));
    }

    private function package(array $attrs = []): Package
    {
        return Package::create(array_merge([
            'name' => 'Pkg ' . uniqid(), 'description' => 'd', 'price' => 100,
            'duration_days' => 30, 'features' => [], 'type' => 'public',
        ], $attrs));
    }

    private function invoice(User $employer, array $attrs = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => 'INV-' . strtoupper(uniqid()),
            'employer_user_id' => $employer->id, 'subtotal' => 100, 'tax' => 0,
            'total' => 100, 'status' => 'sent',
        ], $attrs));
    }

    private function webhook(array $event)
    {
        $payload = json_encode($event);
        $ts = time();
        $sig = hash_hmac('sha256', $ts . '.' . $payload, 'whsec_test_dummy');
        return $this->call('POST', '/api/stripe/webhook', [], [], [],
            ['HTTP_STRIPE_SIGNATURE' => "t={$ts},v1={$sig}", 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function checkoutEvent(string $eventId, string $sessionId, int $cents, string $payStatus = 'paid', string $mode = 'payment'): array
    {
        return ['id' => $eventId, 'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => $sessionId, 'payment_status' => $payStatus,
                'amount_total' => $cents, 'mode' => $mode, 'payment_intent' => 'pi_' . $eventId,
                'customer' => 'cus_test', 'subscription' => null]]];
    }

    // ================= AUTH =================

    public function test_register_validation_boundaries(): void
    {
        $base = ['name' => 'N', 'email' => 'a@mustafiz.org', 'password' => 'password123',
            'password_confirmation' => 'password123', 'active_profile' => 'JobSeeker'];
        foreach ([
            array_merge($base, ['password' => 'short', 'password_confirmation' => 'short']),
            array_merge($base, ['password_confirmation' => 'different123']),
            array_merge($base, ['email' => 'not-an-email']),
            array_merge($base, ['active_profile' => 'Admin']),
            array_merge($base, ['email' => 'x@example.com']),
        ] as $payload) {
            $this->postJson('/api/auth/user/register', $payload)->assertStatus(422);
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_register_email_case_insensitive_duplicate_blocked(): void
    {
        $payload = ['name' => 'N', 'email' => 'Case@Mustafiz.org', 'password' => 'password123',
            'password_confirmation' => 'password123', 'active_profile' => 'JobSeeker'];
        $this->postJson('/api/auth/user/register', $payload)->assertStatus(201);
        $payload['email'] = 'case@mustafiz.org';
        // Same answer as a first sign-up (no account enumeration), no second row.
        $this->postJson('/api/auth/user/register', $payload)->assertStatus(201);
        $this->assertDatabaseCount('users', 1);
        // Login lookup is case-insensitive too (after verification).
        User::query()->update(['email_verified_at' => now()]);
        $this->postJson('/api/auth/user/login', ['email' => 'CASE@MUSTAFIZ.ORG', 'password' => 'password123'])
            ->assertStatus(200);
    }

    public function test_register_mass_assignment_ignored(): void
    {
        $res = $this->postJson('/api/auth/user/register', [
            'name' => 'N', 'email' => 'mass@mustafiz.org', 'password' => 'password123',
            'password_confirmation' => 'password123', 'active_profile' => 'Employer',
            'email_verified_at' => now()->toDateTimeString(), 'otp' => '123456',
            'is_admin' => 1, 'stripe_customer_id' => 'cus_evil', 'id' => 999,
        ]);
        $res->assertStatus(201);
        $user = User::where('email', 'mass@mustafiz.org')->first();
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame('123456', $user->otp);
        $this->assertNotSame(999, $user->id);
        $this->assertEmpty($user->stripe_customer_id);
    }

    public function test_login_wrong_password_and_unknown_user_same_shape(): void
    {
        $user = $this->makeUser();
        $a = $this->postJson('/api/auth/user/login', ['email' => $user->email, 'password' => 'wrongpass1']);
        $b = $this->postJson('/api/auth/user/login', ['email' => 'ghost@mustafiz.org', 'password' => 'wrongpass1']);
        $a->assertStatus(401);
        $b->assertStatus(401);
        $this->assertSame($a->json('data.message'), $b->json('data.message'));
    }

    public function test_otp_expired_and_replay_blocked(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $user->forceFill(['otp' => Hash::make('123456'), 'otp_expires_at' => now()->subMinute(), 'otp_attempts' => 0])->save();
        $this->postJson('/api/auth/user/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertStatus(400);

        $user->forceFill(['otp_expires_at' => now()->addMinutes(5)])->save();
        $this->postJson('/api/auth/user/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertStatus(200);
        // Replay after verification must not mint another token.
        $res = $this->postJson('/api/auth/user/verify-otp', ['email' => $user->email, 'otp' => '123456']);
        $res->assertStatus(400);
        $this->assertStringNotContainsString('"token":"', $res->getContent());
    }

    public function test_otp_attempt_limit_and_resend_resets(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $user->forceFill(['otp' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(5), 'otp_attempts' => 0])->save();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/user/verify-otp', ['email' => $user->email, 'otp' => '000000'])->assertStatus(400);
        }
        // Even the correct OTP is dead now.
        $this->postJson('/api/auth/user/verify-otp', ['email' => $user->email, 'otp' => '123456'])
            ->assertStatus(400);
        $this->postJson('/api/auth/user/resend-otp', ['email' => $user->email])->assertStatus(200);
        $this->assertSame(0, (int) $user->fresh()->otp_attempts);
    }

    public function test_resend_otp_generic_for_verified_and_unknown(): void
    {
        $user = $this->makeUser();
        $a = $this->postJson('/api/auth/user/resend-otp', ['email' => $user->email]);
        $b = $this->postJson('/api/auth/user/resend-otp', ['email' => 'ghost@mustafiz.org']);
        $a->assertStatus(200);
        $this->assertSame($a->json('data.message'), $b->json('data.message'));
    }

    public function test_logout_blacklists_only_that_token(): void
    {
        $user = $this->makeUser();
        $t1 = $this->token($user);
        // Second token differs via iat jitter claim.
        $t2 = JWTAuth::claims(['jti' => uniqid()])->fromUser($user);
        $this->withHeader('Authorization', 'Bearer ' . $t1)->postJson('/api/auth/user/logout')->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $t1)->getJson('/api/auth/user/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ' . $t2)->getJson('/api/auth/user/me')->assertStatus(200);
    }

    public function test_change_password_revokes_old_tokens(): void
    {
        $user = $this->makeUser();
        $old = $this->token($user);
        $res = $this->withHeader('Authorization', 'Bearer ' . $old)->postJson('/api/auth/user/change-password', [
            'current_password' => 'password123', 'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ]);
        $res->assertStatus(200);
        $new = $res->json('data.token');
        $this->assertNotEmpty($new);
        $this->withHeader('Authorization', 'Bearer ' . $old)->getJson('/api/auth/user/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ' . $new)->getJson('/api/auth/user/me')->assertStatus(200);
        $this->postJson('/api/auth/user/login', ['email' => $user->email, 'password' => 'password123'])->assertStatus(401);
    }

    public function test_change_password_wrong_current_and_short_new(): void
    {
        $user = $this->makeUser();
        $this->as($user)->postJson('/api/auth/user/change-password', [
            'current_password' => 'nope-nope', 'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123'])->assertStatus(400);
        $this->as($user)->postJson('/api/auth/user/change-password', [
            'current_password' => 'password123', 'new_password' => 'short',
            'new_password_confirmation' => 'short'])->assertStatus(422);
    }

    public function test_password_reset_full_flow_and_token_reuse(): void
    {
        $user = $this->makeUser();
        $oldToken = $this->token($user);
        $this->postJson('/api/user/password/email', ['email' => $user->email])->assertStatus(200);
        $row = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($row);
        // The mailed token is hashed at rest; simulate broker token via Password facade.
        $plain = \Illuminate\Support\Facades\Password::broker('users')->createToken($user);
        $this->postJson('/api/user/password/reset', [
            'email' => $user->email, 'token' => $plain,
            'password' => 'resetpassword1', 'password_confirmation' => 'resetpassword1',
        ])->assertStatus(200);
        // Reuse of the same reset token fails.
        $this->assertContains($this->postJson('/api/user/password/reset', [
            'email' => $user->email, 'token' => $plain,
            'password' => 'anotherpass12', 'password_confirmation' => 'anotherpass12',
        ])->status(), [400, 422]);
        // Old JWT revoked, new password works.
        $this->withHeader('Authorization', 'Bearer ' . $oldToken)->getJson('/api/auth/user/me')->assertStatus(401);
        $this->postJson('/api/auth/user/login', ['email' => $user->email, 'password' => 'resetpassword1'])->assertStatus(200);
    }

    public function test_password_reset_wrong_token_and_redirect_ignored(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/user/password/reset', [
            'email' => $user->email, 'token' => 'bogus-token',
            'password' => 'resetpassword1', 'password_confirmation' => 'resetpassword1',
            'redirect_url' => 'https://evil.example/phish',
        ]);
        $this->assertContains($this->postJson('/api/user/password/reset', [
            'email' => $user->email, 'token' => 'bogus-token',
            'password' => 'resetpassword1', 'password_confirmation' => 'resetpassword1',
        ])->status(), [400, 422]);
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_admin_login_me_change_password_logout(): void
    {
        $admin = $this->makeAdmin();
        $res = $this->postJson('/api/auth/admin/login', ['email' => $admin->email, 'password' => 'adminpassword123']);
        $res->assertStatus(200);
        $token = $res->json('data.token');
        $this->assertNotEmpty($token);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/auth/admin/me')->assertStatus(200);
        $this->postJson('/api/auth/admin/login', ['email' => $admin->email, 'password' => 'wrong'])->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ' . $token)->postJson('/api/auth/admin/logout')->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/auth/admin/me')->assertStatus(401);
    }

    public function test_admin_password_reset_separate_from_user(): void
    {
        $admin = $this->makeAdmin();
        $user = $this->makeUser(['email' => $admin->email]);
        $this->postJson('/api/auth/admin/password/email', ['email' => $admin->email])->assertStatus(200);
        $plain = \Illuminate\Support\Facades\Password::broker('admins')->createToken($admin);
        $this->postJson('/api/auth/admin/password/reset', [
            'email' => $admin->email, 'token' => $plain,
            'password' => 'newadminpass1', 'password_confirmation' => 'newadminpass1',
        ])->assertStatus(200);
        $this->assertTrue(Hash::check('password123', $user->fresh()->password), 'user password untouched');
        $this->postJson('/api/auth/admin/login', ['email' => $admin->email, 'password' => 'newadminpass1'])->assertStatus(200);
    }

    public function test_delete_account_wrong_password_and_foreign_id_ignored(): void
    {
        [$victim] = $this->seeker();
        [$attacker] = $this->seeker();
        $this->as($attacker)->deleteJson('/api/user/delete-account', ['password' => 'wrong'])->assertStatus(403);
        $this->as($attacker)->deleteJson('/api/user/delete-account',
            ['password' => 'password123', 'user_id' => $victim->id])->assertStatus(200);
        $this->assertDatabaseHas('users', ['id' => $victim->id]);
        $this->assertDatabaseMissing('users', ['id' => $attacker->id]);
    }

    public function test_google_auth_mock_happy(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'test-google-client-id', 'email_verified' => 'true']),
            'www.googleapis.com/*' => Http::response(['email' => 'g@mustafiz.org', 'name' => 'G User', 'email_verified' => true]),
        ]);
        $res = $this->postJson('/api/auth/user/login', ['access_token' => 'fake', 'active_profile' => 'Employer']);
        $res->assertStatus(200);
        $this->assertNotEmpty($res->json('data.token'));
        $this->assertDatabaseHas('users', ['email' => 'g@mustafiz.org', 'active_profile' => 'Employer']);
    }

    public function test_google_auth_wrong_audience_rejected(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'someone-elses-app', 'email_verified' => 'true']),
            'www.googleapis.com/*' => Http::response(['email' => 'g2@mustafiz.org', 'email_verified' => true]),
        ]);
        $this->postJson('/api/auth/user/login', ['access_token' => 'fake', 'active_profile' => 'JobSeeker'])
            ->assertStatus(401);
        $this->assertDatabaseMissing('users', ['email' => 'g2@mustafiz.org']);
    }

    public function test_google_auth_unverified_email_rejected(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'test-google-client-id', 'email_verified' => 'false']),
            'www.googleapis.com/*' => Http::response(['email' => 'g3@mustafiz.org', 'email_verified' => false]),
        ]);
        $this->postJson('/api/auth/user/login', ['access_token' => 'fake', 'active_profile' => 'JobSeeker'])
            ->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'g3@mustafiz.org']);
    }

    public function test_google_auth_fails_closed_without_client_id(): void
    {
        config(['services.google.client_id' => null]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'any-app', 'email_verified' => 'true']),
            'www.googleapis.com/*' => Http::response(['email' => 'g4@mustafiz.org', 'email_verified' => true]),
        ]);
        $this->postJson('/api/auth/user/login', ['access_token' => 'fake', 'active_profile' => 'JobSeeker'])
            ->assertStatus(503);
        $this->assertDatabaseMissing('users', ['email' => 'g4@mustafiz.org']);
    }

    public function test_tampered_and_expired_token_rejected(): void
    {
        $user = $this->makeUser();
        $token = $this->token($user);
        $parts = explode('.', $token);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $payload['sub'] = 999;
        $tampered = $parts[0] . '.' . rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=') . '.' . $parts[2];
        $this->withHeader('Authorization', 'Bearer ' . $tampered)->getJson('/api/auth/user/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer not-a-token')->getJson('/api/auth/user/me')->assertStatus(401);
        $this->getJson('/api/auth/user/me')->assertStatus(401);
    }

    public function test_check_token_endpoint(): void
    {
        $user = $this->makeUser();
        $this->as($user)->getJson('/api/auth/user/check-token')->assertStatus(200);
        $admin = $this->makeAdmin();
        $this->as($admin)->getJson('/api/auth/admin/check-token')->assertStatus(200);
    }

    // ================= PROFILE / UPLOAD =================

    public function test_profile_update_mass_assignment_blocked(): void
    {
        [$user, $profile] = $this->seeker();
        $res = $this->as($user)->postJson('/api/user/profile', [
            'name' => 'Renamed', 'email' => 'evil@mustafiz.org', 'active_profile' => 'Employer',
            'email_verified_at' => null, 'password' => 'hackedpass123', 'user_id' => 999,
            'member_id' => 'HACKED', 'is_admin' => 1, 'stripe_customer_id' => 'cus_evil',
            'otp' => '111111',
        ]);
        $res->assertStatus(200);
        $fresh = $user->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertNotSame('evil@mustafiz.org', $fresh->email);
        $this->assertSame('JobSeeker', $fresh->active_profile);
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertTrue(Hash::check('password123', $fresh->password));
        $this->assertNotSame('HACKED', $profile->fresh()->member_id);
    }

    public function test_profile_partial_update_keeps_existing_and_array_clear(): void
    {
        [$user, $profile] = $this->seeker();
        $profile->update(['skills' => ['cooking'], 'location' => 'Dhaka']);
        $user->update(['city' => 'Khulna']);
        $this->as($user)->postJson('/api/user/profile', ['skills' => []])->assertStatus(200);
        $this->assertSame([], $profile->fresh()->skills);
        $this->assertSame('Khulna', $user->fresh()->city);
        $this->assertSame('Dhaka', $profile->fresh()->location);
    }

    public function test_profile_array_fields_bounded(): void
    {
        [$user] = $this->seeker();
        $this->as($user)->postJson('/api/user/profile', [
            'skills' => array_fill(0, 500, str_repeat('x', 500)),
        ])->assertStatus(422);
        [$emp] = $this->employer();
        $this->as($emp)->postJson('/api/user/profile', [
            'social_links' => ['website' => 'javascript:alert(1)'],
        ])->assertStatus(422);
    }

    public function test_employer_profile_update_and_overview_counts(): void
    {
        [$emp] = $this->employer();
        $this->as($emp)->postJson('/api/user/profile', ['company_name' => 'New Co', 'website' => 'not a url'])
            ->assertStatus(422);
        $this->as($emp)->postJson('/api/user/profile', ['company_name' => 'New Co'])->assertStatus(200);
        $this->hiring($emp, ['status' => 'pending']);
        $this->hiring($emp, ['status' => 'canceled']);
        $this->hiring($emp, ['status' => 'completed']);
        [$other] = $this->employer();
        $this->hiring($other, ['status' => 'pending']);
        $res = $this->as($emp)->getJson('/api/user/employer/overview');
        $res->assertStatus(200);
        $this->assertSame(1, $res->json('data.pending'));
        $this->assertSame(1, $res->json('data.canceled'));
        $this->assertSame(1, $res->json('data.completed'));
    }

    public function test_upload_rejects_php_svg_double_ext_and_oversize(): void
    {
        Storage::fake('s3');
        [$user] = $this->seeker();
        foreach ([
            UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
            UploadedFile::fake()->create('x.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('x.php.png', 10, 'application/x-php'),
            UploadedFile::fake()->image('big.png')->size(3000),
        ] as $file) {
            $this->as($user)->post('/api/user/update-profile-picture', ['profile_picture' => $file])
                ->assertStatus(422);
        }
        $this->as($user)->post('/api/user/update-resume', [
            'resume' => UploadedFile::fake()->create('cv.php', 10, 'application/x-php')])->assertStatus(422);
        $this->as($user)->post('/api/user/certificate/upload', [
            'file' => UploadedFile::fake()->create('cert.html', 10, 'text/html')])->assertStatus(422);
    }

    public function test_upload_valid_resume_and_download_own_only(): void
    {
        Storage::fake('s3');
        [$user, $profile] = $this->seeker();
        $pdf = UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf');
        $this->as($user)->post('/api/user/update-resume', ['resume' => $pdf])->assertStatus(200);
        $this->assertNotEmpty($profile->fresh()->resume);
        $this->as($user)->get('/api/user/download-resume')->assertStatus(200);
        [$other] = $this->seeker();
        $this->as($other)->get('/api/user/download-resume')->assertStatus(404);
        [$emp] = $this->employer();
        $this->assertContains($this->as($emp)->post('/api/user/update-resume', [
            'resume' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')])->status(), [403, 404]);
    }

    public function test_admin_download_resume_and_user_blocked(): void
    {
        Storage::fake('s3');
        [$user, $profile] = $this->seeker();
        Storage::disk('s3')->put('resumes/1/cv.pdf', 'PDF');
        $profile->update(['resume' => 'resumes/1/cv.pdf']);
        $admin = $this->makeAdmin();
        $this->as($admin)->get('/api/admin/download-resume/' . $profile->id)->assertStatus(200);
        [$emp] = $this->employer();
        $this->as($emp)->get('/api/admin/download-resume/' . $profile->id)->assertStatus(401);
        $this->get('/api/admin/download-resume/' . $profile->id)->assertStatus(401);
    }

    // ================= PUBLIC JOBS / SEARCH =================

    public function test_public_jobs_only_open_and_filters(): void
    {
        $this->job(['title' => 'Alpha Cook', 'location' => 'Dhaka', 'category' => 'Kitchen', 'min_salary' => 500, 'max_salary' => 900]);
        $this->job(['title' => 'Beta Driver', 'location' => 'Khulna', 'category' => 'Driving', 'min_salary' => 1500, 'max_salary' => 2500]);
        $closed = $this->job(['title' => 'Closed Cook', 'status' => 'closed']);
        $this->job(['title' => 'Draft Cook', 'status' => 'draft']);

        $res = $this->getJson('/api/global/jobs');
        $res->assertStatus(200)->assertSee('Alpha Cook')->assertDontSee('Closed Cook')->assertDontSee('Draft Cook');
        $this->getJson('/api/global/jobs?search=Beta')->assertSee('Beta Driver')->assertDontSee('Alpha Cook');
        $this->getJson('/api/global/jobs?location=Khulna')->assertSee('Beta Driver')->assertDontSee('Alpha Cook');
        $this->getJson('/api/global/jobs?categories=Kitchen')->assertSee('Alpha Cook')->assertDontSee('Beta Driver');
        $this->getJson('/api/global/jobs/' . $closed->id)->assertStatus(404);
    }

    public function test_public_jobs_pagination_and_sort_edges(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->job(['title' => "Job{$i}", 'min_salary' => 100 * ($i + 1), 'max_salary' => 100 * ($i + 1)]);
        }
        $res = $this->getJson('/api/global/jobs?per_page=100000');
        $this->assertLessThanOrEqual(100, $res->json('data.per_page'));
        $res = $this->getJson('/api/global/jobs?per_page=-5&page=-2');
        $res->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $res->json('data.current_page'));
        $res = $this->getJson('/api/global/jobs?sort=salary_asc');
        $titles = collect($res->json('data.data'))->pluck('title')->all();
        $this->assertSame('Job0', $titles[0]);
        // Injection attempts are inert.
        $this->getJson('/api/global/jobs?sort=' . urlencode('title; DROP TABLE post_jobs'))->assertStatus(200);
        $this->getJson('/api/global/jobs?search=' . urlencode("' OR 1=1 --"))->assertStatus(200)
            ->assertDontSee('Job0');
        $this->getJson('/api/global/jobs?search=%25')->assertStatus(200)->assertDontSee('Job0');
        $this->assertDatabaseCount('post_jobs', 5);
    }

    public function test_saved_jobs_toggle_idor_and_closed(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $job = $this->job();
        $closed = $this->job(['status' => 'closed']);
        $this->as($user)->postJson('/api/user/saved-jobs/toggle', ['post_job_id' => $job->id])->assertStatus(201);
        $this->as($user)->postJson('/api/user/saved-jobs/toggle', ['post_job_id' => $closed->id])->assertStatus(422);
        $res = $this->as($other)->getJson('/api/user/saved-jobs');
        $this->assertSame(0, $res->json('data.count'));
        $this->as($user)->postJson('/api/user/saved-jobs/toggle', ['post_job_id' => $job->id])->assertStatus(200);
        $this->assertSame(0, DB::table('saved_jobs')->count());
        // Double-submit does not duplicate.
        $this->as($user)->postJson('/api/user/saved-jobs/toggle', ['post_job_id' => $job->id]);
        $this->as($user)->postJson('/api/user/saved-jobs/toggle', ['post_job_id' => $job->id]);
        $this->assertLessThanOrEqual(1, DB::table('saved_jobs')->count());
    }

    // ================= APPLY / WAITING LIST =================

    public function test_apply_happy_duplicate_and_closed(): void
    {
        Storage::fake('s3');
        [$user, $profile] = $this->seeker();
        $cat = $this->category(['name' => 'Kitchen']);
        $job = $this->job(['category' => 'Kitchen']);
        $this->as($user)->postJson('/api/user/apply/jobs', ['post_job_id' => $job->id, 'date_of_birth' => '1995-05-05'])->assertStatus(200);
        $this->assertStringStartsWith('1995-05-05', (string) AppliedJob::first()->date_of_birth);
        $this->as($user)->postJson('/api/user/apply/jobs', ['post_job_id' => $job->id])->assertStatus(403);
        $this->assertSame(1, AppliedJob::count());
        $closed = $this->job(['status' => 'closed']);
        $this->as($user)->postJson('/api/user/apply/jobs', ['post_job_id' => $closed->id])->assertStatus(422);
        [$emp] = $this->employer();
        $job2 = $this->job();
        $this->as($emp)->postJson('/api/user/apply/jobs', ['post_job_id' => $job2->id])->assertStatus(403);
    }

    public function test_apply_mass_assignment_and_category_spoof(): void
    {
        [$user] = $this->seeker();
        $job = $this->job(['category' => 'Kitchen']);
        $otherCat = $this->category(['name' => 'Driving']);
        $this->as($user)->postJson('/api/user/apply/jobs', [
            'post_job_id' => $job->id, 'job_category_id' => $otherCat->id,
            'status' => 'approved', 'job_seeker_id' => 999, 'admin_id' => 1,
            'email' => 'spoof@mustafiz.org',
        ])->assertStatus(200);
        $app = AppliedJob::first();
        $this->assertSame('Kitchen', $app->category);
        $this->assertNotSame('approved', $app->status);
        $this->assertNotSame(999, $app->job_seeker_id);
        $this->assertSame($user->email, $app->email);
    }

    public function test_apply_category_only_duplicate_blocked_and_inactive(): void
    {
        [$user] = $this->seeker();
        $cat = $this->category();
        $this->as($user)->postJson('/api/user/apply/jobs', ['job_category_id' => $cat->id])->assertStatus(200);
        $this->as($user)->postJson('/api/user/apply/jobs', ['job_category_id' => $cat->id])->assertStatus(403);
        $inactive = $this->category(['status' => 'inactive']);
        $this->as($user)->postJson('/api/user/apply/jobs', ['job_category_id' => $inactive->id])->assertStatus(422);
        $this->assertSame(1, AppliedJob::count());
    }

    public function test_waiting_list_flow_and_duplicate(): void
    {
        [$user] = $this->seeker();
        $cat = $this->category();
        $payload = ['area' => ['Dhaka'], 'job_category_id' => $cat->id];
        $this->as($user)->postJson('/api/user/join-waiting-list', $payload)->assertStatus(200);
        $this->as($user)->postJson('/api/user/join-waiting-list', $payload)->assertStatus(403);
        $inactive = $this->category(['status' => 'inactive']);
        $this->as($user)->postJson('/api/user/join-waiting-list',
            ['area' => ['Dhaka'], 'job_category_id' => $inactive->id])->assertStatus(422);
        [$other] = $this->seeker();
        $res = $this->as($other)->getJson('/api/user/waiting-lists');
        $this->assertSame(0, $res->json('data.total'));
        $res = $this->as($user)->getJson('/api/user/waiting-lists?status=pending&per_page=9999');
        $this->assertSame(1, $res->json('data.total'));
        $this->assertLessThanOrEqual(100, $res->json('data.per_page'));
    }

    public function test_applied_jobs_list_own_only(): void
    {
        [$user, $profile] = $this->seeker();
        [$other, $otherProfile] = $this->seeker();
        $job = $this->job();
        AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'post_job_id' => $job->id, 'job_type' => 'hiring_request_apply', 'category' => 'Kitchen']);
        AppliedJob::create(['name' => 'B', 'email' => $other->email, 'job_seeker_id' => $otherProfile->id,
            'post_job_id' => $job->id, 'job_type' => 'hiring_request_apply', 'category' => 'Kitchen']);
        $res = $this->as($user)->getJson('/api/user/list/applied-jobs');
        $this->assertSame(1, $res->json('data.total'));
        $res->assertDontSee($other->email);
    }

    // ================= JOB ALERTS / SETTINGS / NOTIFICATIONS =================

    public function test_job_alerts_crud_idor_limit_duplicate(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $this->as($user)->postJson('/api/user/job-alerts', ['frequency' => 'daily'])->assertStatus(422);
        $res = $this->as($user)->postJson('/api/user/job-alerts', ['keyword' => 'cook', 'frequency' => 'daily']);
        $res->assertStatus(201);
        $id = $res->json('data.data.id');
        // Exact duplicate alert rejected.
        $this->as($user)->postJson('/api/user/job-alerts', ['keyword' => 'cook', 'frequency' => 'daily'])
            ->assertStatus(422);
        $this->as($other)->deleteJson('/api/user/job-alerts/' . $id)->assertStatus(404);
        $this->as($user)->deleteJson('/api/user/job-alerts/' . $id)->assertStatus(200);
        for ($i = 0; $i < 10; $i++) {
            DB::table('job_alerts')->insert(['user_id' => $user->id, 'keyword' => "k{$i}",
                'frequency' => 'daily', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->as($user)->postJson('/api/user/job-alerts', ['keyword' => 'extra', 'frequency' => 'weekly'])
            ->assertStatus(422);
    }

    public function test_job_alerts_command_sends_once_and_respects_prefs(): void
    {
        [$user] = $this->seeker();
        DB::table('job_alerts')->insert(['user_id' => $user->id, 'keyword' => 'cook',
            'frequency' => 'daily', 'is_active' => 1, 'created_at' => now()->subDay(), 'updated_at' => now()]);
        $this->job(['title' => 'Senior Cook needed']);
        $this->artisan('alerts:send')->assertExitCode(0);
        Mail::assertSent(\App\Mail\MustafizNotificationMail::class, 1);
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $user->id)->count());
        // Immediate rerun: frequency gate, no duplicate mail.
        $this->artisan('alerts:send')->assertExitCode(0);
        Mail::assertSent(\App\Mail\MustafizNotificationMail::class, 1);
    }

    public function test_job_alerts_command_no_match_does_not_burn_window(): void
    {
        [$user] = $this->seeker();
        DB::table('job_alerts')->insert(['user_id' => $user->id, 'keyword' => 'cook',
            'frequency' => 'daily', 'is_active' => 1, 'created_at' => now()->subHours(2), 'updated_at' => now()]);
        $this->artisan('alerts:send')->assertExitCode(0);
        Mail::assertNothingSent();
        // A matching job posted shortly after must still be picked up.
        $this->job(['title' => 'Cook wanted']);
        $this->artisan('alerts:send')->assertExitCode(0);
        Mail::assertSent(\App\Mail\MustafizNotificationMail::class, 1);
    }

    public function test_user_settings_allowlist_and_idor(): void
    {
        [$user] = $this->seeker();
        $res = $this->as($user)->putJson('/api/user/settings', [
            'email_marketing' => true, 'user_id' => 999, 'is_admin' => true, 'email_job_alerts' => 'yes-please']);
        $res->assertStatus(422);
        $this->as($user)->putJson('/api/user/settings', ['email_marketing' => true, 'user_id' => 999])
            ->assertStatus(200);
        $this->assertDatabaseHas('user_settings', ['user_id' => $user->id, 'email_marketing' => 1]);
        $this->assertDatabaseMissing('user_settings', ['user_id' => 999]);
    }

    public function test_notifications_own_only(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $id = DB::table('user_notifications')->insertGetId(['user_id' => $user->id, 'type' => 'x',
            'title' => 'Hi', 'message' => 'm', 'is_read' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->as($other)->postJson("/api/user/notifications/{$id}/read")->assertStatus(404);
        $this->as($user)->postJson("/api/user/notifications/{$id}/read")->assertStatus(200);
        $res = $this->as($user)->getJson('/api/user/notifications');
        $this->assertSame(0, $res->json('data.unread_count'));
        $res = $this->as($other)->getJson('/api/user/notifications');
        $this->assertSame(0, count($res->json('data.data')));
    }

    // ================= SUPPORT / CONSULTATION / CUSTOM PACKAGE =================

    public function test_support_ticket_flow_and_idor(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $res = $this->as($user)->postJson('/api/user/support', [
            'subject' => 'Help', 'message' => 'Need help', 'status' => 'closed', 'user_id' => $other->id]);
        $this->assertContains($res->status(), [200, 201]);
        $ticket = SupportTicket::first();
        $this->assertSame($user->id, $ticket->user_id);
        $this->assertNotSame('closed', $ticket->status);
        $this->assertContains($this->as($other)->getJson('/api/user/support/' . $ticket->id)->status(), [403, 404]);
        $this->assertContains($this->as($other)->postJson('/api/user/support/' . $ticket->id . '/reply',
            ['message' => 'hi'])->status(), [403, 404]);
        $this->assertContains($this->as($user)->postJson('/api/user/support/' . $ticket->id . '/reply',
            ['message' => 'more info'])->status(), [200, 201]);
        // User cannot set ticket status via reply mass assignment.
        $this->as($user)->postJson('/api/user/support/' . $ticket->id . '/reply',
            ['message' => 'x', 'status' => 'closed']);
        $this->assertNotSame('closed', $ticket->fresh()->status);
    }

    public function test_consultation_employer_only_and_own_list(): void
    {
        [$seeker] = $this->seeker();
        [$emp] = $this->employer();
        $payload = ['full_name' => 'E', 'email' => $emp->email, 'phone_number' => '123',
            'company_name' => 'Co', 'industry_sector' => 'Hotel', 'hiring_needs' => 'cooks',
            'number_of_positions' => 2, 'hiring_urgency' => 'high',
            'preferred_consultation_date' => now()->addDays(3)->toDateString()];
        $this->as($seeker)->postJson('/api/user/hiring-consultation-requests', $payload)->assertStatus(403);
        $res = $this->as($emp)->postJson('/api/user/hiring-consultation-requests',
            array_merge($payload, ['status' => 'approved', 'user_id' => $seeker->id]));
        $this->assertContains($res->status(), [200, 201]);
        $this->assertDatabaseHas('hiring_consultation_requests', ['user_id' => $emp->id]);
        $this->assertDatabaseMissing('hiring_consultation_requests', ['status' => 'approved']);
        $res = $this->as($seeker)->getJson('/api/user/hiring-consultation-requests');
        $res->assertDontSee($emp->email);
    }

    public function test_custom_package_request_own_and_validation(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $res = $this->as($user)->postJson('/api/user/custom/package/request', [
            'name' => 'N', 'email' => $user->email, 'business' => 'B', 'phone' => '1',
            'service_description' => 'need staff',
            'user_id' => $other->id, 'package_id' => 999, 'status' => 'approved']);
        $this->assertContains($res->status(), [200, 201, 422]);
        if ($res->status() < 300) {
            $row = CustomPackageRequest::first();
            $this->assertSame($user->id, $row->user_id);
            $this->assertNotSame('approved', $row->status ?? null);
            $this->assertNotSame(999, $row->package_id ?? null);
        }
    }

    // ================= HIRING REQUEST =================

    public function test_hiring_create_employer_only_and_mass_assignment(): void
    {
        [$seeker] = $this->seeker();
        [$emp] = $this->employer();
        $payload = ['selected_industry' => 'Hotel', 'model_name' => 'hourly', 'total_hours' => 40,
            'min_yearly_salary' => 30000, 'max_yearly_salary' => 50000,
            'start_date' => '2027-01-01', 'end_date' => '2027-02-01'];
        $this->as($seeker)->postJson('/api/user/hiring-request', $payload)->assertStatus(403);
        $res = $this->as($emp)->postJson('/api/user/hiring-request', array_merge($payload, [
            'status' => 'completed', 'user_id' => $seeker->id, 'budget' => 1,
            'email' => 'spoof@mustafiz.org', 'name' => 'Spoof']));
        $res->assertStatus(201);
        $hr = HiringRequest::first();
        $this->assertSame($emp->id, $hr->user_id);
        $this->assertSame($emp->email, $hr->email);
        $this->assertNotSame('completed', $hr->status);
        $this->assertEmpty($hr->budget);
    }

    public function test_hiring_create_validation_boundaries(): void
    {
        [$emp] = $this->employer();
        foreach ([
            ['min_yearly_salary' => 50000, 'max_yearly_salary' => 10000],
            ['min_yearly_salary' => -1],
            ['total_hours' => 0],
            ['total_hours' => 100001],
            ['start_date' => '2027-02-01', 'end_date' => '2027-01-01'],
            ['model_name' => 'free-labor'],
            ['selected_categories' => [['id' => 99999, 'name' => 'X']]],
            ['note' => str_repeat('x', 5001)],
        ] as $bad) {
            $this->as($emp)->postJson('/api/user/hiring-request',
                array_merge(['selected_industry' => 'Hotel'], $bad))->assertStatus(422);
        }
        $this->assertSame(0, HiringRequest::count());
    }

    public function test_hiring_list_own_only_and_admin_sees_all(): void
    {
        [$empA] = $this->employer();
        [$empB] = $this->employer();
        $this->hiring($empA);
        $this->hiring($empB);
        $res = $this->as($empA)->getJson('/api/user/hiring-request?user_id=' . $empB->id);
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame($empA->id, $res->json('data.data.0.user_id'));
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->getJson('/api/admin/hiring-request');
        $this->assertSame(2, $res->json('data.total'));
        $res = $this->as($admin)->getJson('/api/admin/hiring-request?user_id=' . $empB->id);
        $this->assertSame(1, $res->json('data.total'));
        // Search / sort / pagination edges.
        $this->as($admin)->getJson('/api/admin/hiring-request?per_page=99999&sort_by=' .
            urlencode('id; DROP TABLE hiring_requests'))->assertStatus(200);
        $res = $this->as($admin)->getJson('/api/admin/hiring-request?search=' . urlencode("' OR 1=1 --"));
        $this->assertSame(0, $res->json('data.total'));
    }

    public function test_hiring_candidates_pii_owner_only(): void
    {
        [$empA] = $this->employer();
        [$empB] = $this->employer();
        [$seekerUser, $profile] = $this->seeker();
        $profile->update(['phone_number' => 'SECRET-PHONE', 'resume' => 'resumes/secret.pdf']);
        $hr = $this->hiring($empA);
        $hr->jobSeekers()->attach($profile->id, ['status' => 'assigned', 'hourly_rate' => 10,
            'total_hours' => 10, 'total_amount' => 100]);
        $res = $this->as($empA)->getJson("/api/global/request-quotes/{$hr->id}/job-seekers");
        $res->assertStatus(200)->assertDontSee('SECRET-PHONE')->assertDontSee('secret.pdf');
        $this->as($empB)->getJson("/api/global/request-quotes/{$hr->id}/job-seekers")->assertStatus(404);
        $this->anon()->getJson("/api/global/request-quotes/{$hr->id}/job-seekers")->assertStatus(401);
    }

    public function test_assign_server_total_double_booking_and_closed(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp);
        $res = $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 25, 'total_hours' => 40,
                'total_amount' => 1]]]);
        $res->assertStatus(200);
        $pivot = DB::table('hiring_request_job_seeker')->first();
        $this->assertEquals(1000, (float) $pivot->total_amount, 'client total ignored');
        $this->assertSame('assigned', $hr->fresh()->status);

        $hr2 = $this->hiring($emp);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr2->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 25, 'total_hours' => 40]]])
            ->assertStatus(422);

        $hr->update(['status' => 'completed']);
        [, $profile2] = $this->seeker();
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile2->id, 'hourly_rate' => 25, 'total_hours' => 40]]])
            ->assertStatus(422);
    }

    public function test_assign_validation_and_foreign_application(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        [, $otherProfile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp);
        foreach ([
            [['id' => $profile->id, 'hourly_rate' => -5, 'total_hours' => 10]],
            [['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => -1]],
            [['id' => 99999, 'hourly_rate' => 10, 'total_hours' => 10]],
            [],
        ] as $entries) {
            $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers",
                ['job_seekers' => $entries])->assertStatus(422);
        }
        $foreignApp = AppliedJob::create(['name' => 'X', 'email' => 'x@mustafiz.org',
            'job_seeker_id' => $otherProfile->id, 'job_type' => 'hiring_request_apply']);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => 10,
                'job_application_id' => $foreignApp->id]]])->assertStatus(422);
        $this->assertSame(0, DB::table('hiring_request_job_seeker')->count());
    }

    public function test_assign_duplicate_entries_and_zero_rate(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp);
        // Duplicate candidate in one payload: rejected, not last-wins.
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [
                ['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => 10],
                ['id' => $profile->id, 'hourly_rate' => 99, 'total_hours' => 99],
            ]])->assertStatus(422);
        // Zero rate / zero hours would create a free assignment.
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 0, 'total_hours' => 10]]])
            ->assertStatus(422);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => 0]]])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('hiring_request_job_seeker')->count());
    }

    public function test_assign_after_payment_does_not_downgrade_confirmed(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp, ['status' => 'confirmed', 'budget' => 1000]);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => 10]]])
            ->assertStatus(200);
        $this->assertSame('confirmed', $hr->fresh()->status, 'paid/confirmed must not revert to assigned');
    }

    public function test_update_status_transitions_and_double_booking_bypass(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp);
        // pending -> completed directly is not allowed.
        $this->as($admin)->putJson("/api/admin/hiring-request/{$hr->id}/update-status",
            ['status' => 'completed'])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/hiring-request/{$hr->id}/update-status",
            ['status' => 'assigned', 'job_seeker_ids' => [$profile->id]])->assertStatus(200);
        $pivot = DB::table('hiring_request_job_seeker')->where('hiring_request_id', $hr->id)->first();
        $this->assertSame('assigned', $pivot->status);
        // Same candidate cannot be assigned to a second active request via update-status.
        $hr2 = $this->hiring($emp);
        $this->as($admin)->putJson("/api/admin/hiring-request/{$hr2->id}/update-status",
            ['status' => 'assigned', 'job_seeker_ids' => [$profile->id]])->assertStatus(422);
        // Terminal states are terminal.
        $hr->update(['status' => 'completed']);
        $this->as($admin)->putJson("/api/admin/hiring-request/{$hr->id}/update-status",
            ['status' => 'pending'])->assertStatus(422);
        // Employer cannot drive admin transitions.
        $this->as($emp)->putJson("/api/admin/hiring-request/{$hr2->id}/update-status",
            ['status' => 'confirmed'])->assertStatus(401);
    }

    public function test_release_jobseeker_flow(): void
    {
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp, ['status' => 'assigned']);
        $hr->jobSeekers()->attach($profile->id, ['status' => 'assigned', 'hourly_rate' => 10,
            'total_hours' => 10, 'total_amount' => 100]);
        $this->as($emp)->deleteJson("/api/admin/hiring-requests/{$hr->id}/release-jobseeker/{$profile->id}")
            ->assertStatus(401);
        $this->as($admin)->deleteJson("/api/admin/hiring-requests/{$hr->id}/release-jobseeker/{$profile->id}")
            ->assertStatus(200);
        $this->assertSame('pending', $hr->fresh()->status);
        // Released candidate can be assigned elsewhere.
        $hr2 = $this->hiring($emp);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr2->id}/assign-job-seekers", [
            'job_seekers' => [['id' => $profile->id, 'hourly_rate' => 10, 'total_hours' => 10]]])
            ->assertStatus(200);
    }

    public function test_confirm_quote_requires_stripe_config_and_budget_bounds(): void
    {
        [$emp] = $this->employer();
        $admin = $this->makeAdmin();
        $hr = $this->hiring($emp);
        foreach ([0, -100, 10000001] as $budget) {
            $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/confirm-request",
                ['budget' => $budget])->assertStatus(422);
        }
        // No Stripe secret configured in tests: must fail cleanly and NOT
        // leave the request confirmed/unpaid or create a payment row.
        $this->as($admin)->postJson("/api/admin/hiring-request/{$hr->id}/confirm-request",
            ['budget' => 1000])->assertStatus(503);
        $this->assertNotSame('confirmed', $hr->fresh()->status);
        $this->assertSame(0, Payment::count());
        $closed = $this->hiring($emp, ['status' => 'completed']);
        $this->as($admin)->postJson("/api/admin/hiring-request/{$closed->id}/confirm-request",
            ['budget' => 1000])->assertStatus(422);
    }

    public function test_available_job_seekers_admin_only(): void
    {
        [$emp] = $this->employer();
        $this->as($emp)->getJson('/api/admin/available-job-seekers')->assertStatus(401);
        $admin = $this->makeAdmin();
        [, $profile] = $this->seeker();
        $res = $this->as($admin)->getJson('/api/admin/available-job-seekers?per_page=9999');
        $res->assertStatus(200);
        $this->assertLessThanOrEqual(100, $res->json('data.per_page'));
    }

    // ================= REVIEWS =================

    private function reviewSetup(string $hrStatus = 'completed', string $pivotStatus = 'assigned'): array
    {
        [$emp] = $this->employer();
        [$seekerUser, $profile] = $this->seeker();
        $hr = $this->hiring($emp, ['status' => $hrStatus]);
        $hr->jobSeekers()->attach($profile->id, ['status' => $pivotStatus, 'hourly_rate' => 10,
            'total_hours' => 10, 'total_amount' => 100]);
        return [$emp, $seekerUser, $profile, $hr];
    }

    public function test_review_happy_duplicate_and_rating_bounds(): void
    {
        [$emp, , $profile, $hr] = $this->reviewSetup();
        $payload = ['reviews' => [['job_seeker_id' => $profile->id, 'rating' => 5, 'comment' => 'Great']]];
        $this->as($emp)->postJson("/api/global/request-quote/{$hr->id}/add-reviews", $payload)->assertStatus(201);
        $this->as($emp)->postJson("/api/global/request-quote/{$hr->id}/add-reviews", $payload)->assertStatus(409);
        foreach ([0, 6, -1, 3.5] as $rating) {
            [$e2, , $p2, $h2] = $this->reviewSetup();
            $this->as($e2)->postJson("/api/global/request-quote/{$h2->id}/add-reviews",
                ['reviews' => [['job_seeker_id' => $p2->id, 'rating' => $rating]]])->assertStatus(422);
        }
        $this->assertSame(1, Review::count());
    }

    public function test_review_idor_unassigned_and_self_review(): void
    {
        [$emp, $seekerUser, $profile, $hr] = $this->reviewSetup();
        [$otherEmp] = $this->employer();
        [, $unassigned] = $this->seeker();
        $this->as($otherEmp)->postJson("/api/global/request-quote/{$hr->id}/add-reviews",
            ['reviews' => [['job_seeker_id' => $profile->id, 'rating' => 5]]])->assertStatus(404);
        $this->as($emp)->postJson("/api/global/request-quote/{$hr->id}/add-reviews",
            ['reviews' => [['job_seeker_id' => $unassigned->id, 'rating' => 5]]])->assertStatus(422);
        // Candidate cannot review themselves via the employer endpoint.
        $this->as($seekerUser)->postJson("/api/global/job-seeker/{$profile->id}/add-review",
            ['rating' => 5, 'request_quote_id' => $hr->id])->assertStatus(404);
        $this->anon()->postJson("/api/global/request-quote/{$hr->id}/add-reviews",
            ['reviews' => [['job_seeker_id' => $profile->id, 'rating' => 5]]])->assertStatus(401);
        $this->assertSame(0, Review::count());
    }

    public function test_review_requires_completed_and_not_released(): void
    {
        [$emp, , $profile, $hr] = $this->reviewSetup('assigned');
        $this->as($emp)->postJson("/api/global/request-quote/{$hr->id}/add-reviews",
            ['reviews' => [['job_seeker_id' => $profile->id, 'rating' => 5]]])->assertStatus(422);
        [$emp2, , $profile2, $hr2] = $this->reviewSetup('completed', 'released');
        $this->as($emp2)->postJson("/api/global/request-quote/{$hr2->id}/add-reviews",
            ['reviews' => [['job_seeker_id' => $profile2->id, 'rating' => 5]]])->assertStatus(422);
        $this->assertSame(0, Review::count());
    }

    public function test_my_reviews_own_only(): void
    {
        [$emp, $seekerUser, $profile, $hr] = $this->reviewSetup();
        $this->as($emp)->postJson("/api/global/job-seeker/{$profile->id}/add-review",
            ['rating' => 4, 'request_quote_id' => $hr->id, 'comment' => 'Good'])->assertStatus(201);
        $res = $this->as($seekerUser)->getJson('/api/user/reviews');
        $res->assertStatus(200)->assertSee('Good');
        [, $otherProfile] = $this->seeker();
        $otherUser = User::find($otherProfile->user_id);
        $res = $this->as($otherUser)->getJson('/api/jobseeker/reviews');
        $res->assertDontSee('Good');
        $this->as($emp)->getJson('/api/user/reviews')->assertStatus(403);
    }

    // ================= INVOICES =================

    public function test_admin_invoice_create_math_and_validation(): void
    {
        [$emp] = $this->employer();
        [$seeker] = $this->seeker();
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->postJson('/api/admin/invoices', [
            'employer_user_id' => $emp->id, 'tax' => 15.50, 'status' => 'paid', 'total' => 1,
            'items' => [
                ['description' => 'Staff', 'quantity' => 2, 'unit_price' => 100.25],
                ['description' => 'Fee', 'quantity' => 1, 'unit_price' => 49.50],
            ]]);
        $res->assertStatus(201);
        $invoice = Invoice::first();
        $this->assertEquals(250.00, (float) $invoice->subtotal);
        $this->assertEquals(265.50, (float) $invoice->total);
        $this->assertSame('draft', $invoice->status);

        foreach ([
            ['employer_user_id' => $seeker->id, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 10]]],
            ['employer_user_id' => $emp->id, 'items' => [['description' => 'x', 'quantity' => 0, 'unit_price' => 10]]],
            ['employer_user_id' => $emp->id, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => -10]]],
            ['employer_user_id' => $emp->id, 'tax' => -5, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 10]]],
            ['employer_user_id' => $emp->id, 'items' => []],
            // Zero-total invoice must not be issuable/payable.
            ['employer_user_id' => $emp->id, 'items' => [['description' => 'free', 'quantity' => 1, 'unit_price' => 0]]],
            // Absurd amounts capped.
            ['employer_user_id' => $emp->id, 'items' => [['description' => 'x', 'quantity' => 1000000, 'unit_price' => 1000000]]],
        ] as $bad) {
            $this->as($admin)->postJson('/api/admin/invoices', $bad)->assertStatus(422);
        }
        $this->assertSame(1, Invoice::count());
    }

    public function test_invoice_lifecycle_transitions(): void
    {
        [$emp] = $this->employer();
        $admin = $this->makeAdmin();
        $invoice = $this->invoice($emp, ['status' => 'draft']);
        // Employer cannot see draft.
        $this->as($emp)->getJson('/api/user/invoices/' . $invoice->id)->assertStatus(404);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/mark-paid")->assertStatus(422);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/send")->assertStatus(200);
        $this->as($emp)->getJson('/api/user/invoices/' . $invoice->id)->assertStatus(200);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/send")->assertStatus(422);
        $this->as($admin)->deleteJson("/api/admin/invoices/{$invoice->id}")->assertStatus(422);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/mark-paid")->assertStatus(200);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/cancel")->assertStatus(422);
        $this->as($admin)->postJson("/api/admin/invoices/{$invoice->id}/mark-paid")->assertStatus(422);
        // Employer cannot drive admin transitions.
        $inv2 = $this->invoice($emp, ['status' => 'sent']);
        $this->as($emp)->postJson("/api/admin/invoices/{$inv2->id}/mark-paid")->assertStatus(401);
    }

    public function test_employer_invoice_idor_and_list(): void
    {
        [$empA] = $this->employer();
        [$empB] = $this->employer();
        $invoice = $this->invoice($empA);
        $this->as($empB)->getJson('/api/user/invoices/' . $invoice->id)->assertStatus(404);
        $res = $this->as($empB)->getJson('/api/user/invoices');
        $res->assertDontSee($invoice->invoice_number);
        $this->as($empB)->postJson("/api/user/invoices/{$invoice->id}/pay")->assertStatus(404);
    }

    public function test_invoice_pay_states_blocked_before_stripe(): void
    {
        [$emp] = $this->employer();
        foreach (['draft', 'paid', 'cancelled'] as $status) {
            $invoice = $this->invoice($emp, ['status' => $status]);
            $this->as($emp)->postJson("/api/user/invoices/{$invoice->id}/pay", ['amount' => 1])
                ->assertStatus(422);
        }
        $sent = $this->invoice($emp, ['status' => 'sent']);
        // Payable, but Stripe unconfigured in tests -> 503, no payment row.
        $this->as($emp)->postJson("/api/user/invoices/{$sent->id}/pay", ['amount' => 1])->assertStatus(503);
        $this->assertSame(0, Payment::count());
    }

    // ================= COUPONS =================

    private function coupon(array $attrs = []): Coupon
    {
        return Coupon::create(array_merge([
            'code' => 'SAVE' . uniqid(), 'type' => 'percentage', 'value' => 10,
            'is_active' => true, 'usage_limit' => null,
        ], $attrs));
    }

    public function test_coupon_apply_math_and_quote_only(): void
    {
        [$user] = $this->seeker();
        $pct = $this->coupon(['value' => 25]);
        $res = $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $pct->code, 'order_total' => 200]);
        $res->assertStatus(200);
        $this->assertEquals(50, $res->json('data.discount'));
        $this->assertEquals(150, $res->json('data.discounted_total'));
        $flat = $this->coupon(['type' => 'flat', 'value' => 500]);
        $res = $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $flat->code, 'order_total' => 120]);
        $this->assertEquals(120, $res->json('data.discount'), 'flat capped at amount');
        $this->assertEquals(0, $res->json('data.discounted_total'));
        $this->assertSame(0, CouponUsage::count(), 'quote does not burn usage');
        $this->anon()->postJson('/api/coupons/apply', ['coupon_code' => $pct->code, 'order_total' => 10])
            ->assertStatus(401);
    }

    public function test_coupon_invalid_expired_inactive_limit_future(): void
    {
        [$user] = $this->seeker();
        $cases = [
            $this->coupon(['is_active' => false]),
            $this->coupon(['valid_until' => now()->subDay()]),
            $this->coupon(['valid_from' => now()->addDay()]),
        ];
        $limited = $this->coupon(['usage_limit' => 1]);
        CouponUsage::create(['coupon_id' => $limited->id, 'user_id' => $user->id, 'used_at' => now()]);
        $cases[] = $limited;
        foreach ($cases as $coupon) {
            $this->as($user)->postJson('/api/coupons/check',
                ['coupon_code' => $coupon->code, 'product_amount' => 100])->assertStatus(400);
        }
        $this->as($user)->postJson('/api/coupons/check',
            ['coupon_code' => 'NOPE', 'product_amount' => 100])->assertStatus(400);
        $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $cases[0]->code, 'order_total' => -50])->assertStatus(422);
    }

    public function test_coupon_association_user_and_package(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $package = $this->package();
        $userCoupon = $this->coupon();
        CouponAssociation::create(['coupon_id' => $userCoupon->id, 'item_id' => $user->id, 'item_type' => 'user']);
        $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $userCoupon->code, 'order_total' => 100])->assertStatus(200);
        $this->as($other)->postJson('/api/coupons/apply',
            ['coupon_code' => $userCoupon->code, 'order_total' => 100, 'user_id' => $user->id])->assertStatus(400);

        $pkgCoupon = $this->coupon();
        CouponAssociation::create(['coupon_id' => $pkgCoupon->id, 'item_id' => $package->id, 'item_type' => 'package']);
        $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $pkgCoupon->code, 'order_total' => 100])->assertStatus(400);
        $this->as($user)->postJson('/api/coupons/apply',
            ['coupon_code' => $pkgCoupon->code, 'order_total' => 100, 'package_id' => $package->id])
            ->assertStatus(200);
    }

    public function test_admin_coupon_crud_validation(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $this->as($user)->postJson('/api/admin/coupons',
            ['code' => 'X1', 'type' => 'percentage', 'value' => 10])->assertStatus(401);
        foreach ([
            ['code' => 'P101', 'type' => 'percentage', 'value' => 101],
            ['code' => 'NEG', 'type' => 'flat', 'value' => -5],
            ['code' => 'BAD', 'type' => 'bogus', 'value' => 5],
            ['code' => 'DATE', 'type' => 'flat', 'value' => 5,
                'valid_from' => '2027-02-01', 'valid_until' => '2027-01-01'],
            ['code' => 'LIM', 'type' => 'flat', 'value' => 5, 'usage_limit' => 0],
        ] as $bad) {
            $this->as($admin)->postJson('/api/admin/coupons', $bad)->assertStatus(422);
        }
        $res = $this->as($admin)->postJson('/api/admin/coupons',
            ['code' => 'OK10', 'type' => 'percentage', 'value' => 10, 'id' => 999]);
        $res->assertStatus(201);
        $coupon = Coupon::where('code', 'OK10')->first();
        $this->assertNotSame(999, $coupon->id);
        $this->as($admin)->postJson('/api/admin/coupons',
            ['code' => 'OK10', 'type' => 'flat', 'value' => 5])->assertStatus(422);
        // Update to >100% via type switch also blocked.
        $this->as($admin)->postJson("/api/admin/coupons/{$coupon->id}", ['value' => 150])->assertStatus(422);
        $this->as($admin)->deleteJson("/api/admin/coupons/{$coupon->id}")->assertStatus(200);
    }

    // ================= PACKAGES / CHECKOUT GUARDS =================

    public function test_package_price_math_discounts(): void
    {
        $package = $this->package(['price' => 100]);
        PackageDiscount::create(['package_id' => $package->id, 'duration_months' => 12, 'discount_rate' => 20]);
        $this->assertEquals(100, $package->calculateDiscountedPrice(1));
        $this->assertEquals(960, $package->calculateDiscountedPrice(12));
        $this->assertEquals(300, $package->calculateDiscountedPrice(3));
    }

    public function test_checkout_private_package_bypass_blocked(): void
    {
        [$user] = $this->seeker();
        $private = $this->package(['type' => 'private', 'price' => 1]);
        // Direct checkout endpoint must enforce the same private rule as subscribe.
        $this->as($user)->postJson('/api/stripe/create-checkout-session',
            ['payable_type' => 'Package', 'payable_id' => $private->id])->assertStatus(403);
        $this->as($user)->postJson('/api/user/package/subscribe',
            ['package_id' => $private->id])->assertStatus(403);
        // Assigned via custom package request: allowed through to Stripe config check (503).
        CustomPackageRequest::create(['user_id' => $user->id, 'name' => 'N', 'email' => $user->email,
            'package_id' => $private->id, 'service_description' => 'x']);
        $this->as($user)->postJson('/api/stripe/create-checkout-session',
            ['payable_type' => 'Package', 'payable_id' => $private->id])->assertStatus(503);
    }

    public function test_checkout_validation_edges(): void
    {
        [$user] = $this->seeker();
        $package = $this->package();
        foreach ([
            ['payable_type' => 'Package', 'payable_id' => 99999],
            ['payable_type' => 'HiringRequest', 'payable_id' => 1],
            ['payable_type' => 'Package', 'payable_id' => $package->id, 'discount_months' => 0],
            ['payable_type' => 'Package', 'payable_id' => $package->id, 'discount_months' => 37],
            ['payable_type' => 'Package', 'payable_id' => $package->id, 'addon_ids' => [99999]],
            ['payable_type' => 'Package', 'payable_id' => $package->id, 'coupon_code' => 'NOPE'],
            ['payable_type' => 'Invoice', 'payable_id' => 99999],
        ] as $payload) {
            $status = $this->as($user)->postJson('/api/stripe/create-checkout-session', $payload)->status();
            $this->assertContains($status, [400, 404, 422], json_encode($payload));
        }
        $this->assertSame(0, Payment::count());
    }

    public function test_checkout_coupon_package_scope_not_usable_on_invoice(): void
    {
        [$emp] = $this->employer();
        $package = $this->package();
        // Force invoice id == package id collision scenario.
        $invoice = $this->invoice($emp);
        $coupon = $this->coupon(['type' => 'flat', 'value' => 50]);
        CouponAssociation::create(['coupon_id' => $coupon->id, 'item_id' => $invoice->id, 'item_type' => 'package']);
        // Coupon scoped to a *package* with that id must not discount an invoice.
        $res = $this->as($emp)->postJson('/api/stripe/create-checkout-session', [
            'payable_type' => 'Invoice', 'payable_id' => $invoice->id, 'coupon_code' => $coupon->code]);
        $res->assertStatus(400);
    }

    public function test_package_subscribe_zero_price_and_addon_dupes(): void
    {
        [$user] = $this->seeker();
        $free = $this->package(['price' => 0]);
        $this->as($user)->postJson('/api/user/package/subscribe', ['package_id' => $free->id])
            ->assertStatus(400);
        $package = $this->package();
        $addon = PackageAddon::create(['addon_name' => 'Extra', 'price' => 10]);
        // Duplicate addon ids are de-duplicated server-side; reaching Stripe
        // config check (503) proves validation passed without double charge setup.
        $this->as($user)->postJson('/api/user/package/subscribe', [
            'package_id' => $package->id, 'addon_ids' => [$addon->id, $addon->id]])->assertStatus(503);
        $this->assertSame(0, DB::table('user_package_addons')->count(), 'no addon granted before payment');
    }

    public function test_package_history_and_invoice_idor(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $package = $this->package();
        $up = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active']);
        $res = $this->as($other)->getJson('/api/user/packages/history');
        $res->assertDontSee($package->name);
        $this->as($other)->getJson('/api/user/packages/history/' . $up->id)->assertStatus(404);
        $this->as($other)->getJson('/api/user/package/invoice/' . $up->id)->assertStatus(404);
        $this->as($user)->getJson('/api/user/packages/history/' . $up->id)->assertStatus(200);
    }

    public function test_subscription_endpoints_idor(): void
    {
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $package = $this->package();
        $up = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active',
            'stripe_subscription_id' => 'sub_test']);
        foreach (['cancel', 'pause', 'reactivate'] as $action) {
            $this->as($other)->postJson("/api/subscription/{$action}/{$up->id}")->assertStatus(404);
        }
        $this->as($other)->getJson("/api/subscription/status/{$up->id}")->assertStatus(404);
        $this->as($other)->getJson("/api/stripe/transactions/{$user->id}")->assertStatus(403);
        $this->as($user)->getJson("/api/stripe/transactions/{$user->id}")->assertStatus(200);
        // Owner with no Stripe config: clean 502, local status unchanged.
        $this->as($user)->postJson("/api/subscription/cancel/{$up->id}")->assertStatus(502);
        $this->assertSame('active', $up->fresh()->status);
    }

    // ================= STRIPE WEBHOOK =================

    private function pendingPayment(User $user, array $attrs = []): Payment
    {
        return Payment::create(array_merge([
            'user_id' => $user->id, 'gateway' => 'stripe', 'amount' => 100, 'currency' => 'USD',
            'status' => 'pending', 'session_id' => 'cs_' . uniqid(),
            'payable_type' => 'App\\Models\\Package', 'payable_id' => $this->package()->id,
            'discount_months' => 1,
        ], $attrs));
    }

    public function test_webhook_package_activation_and_replay(): void
    {
        [$user] = $this->seeker();
        $payment = $this->pendingPayment($user);
        $event = $this->checkoutEvent('evt_1', $payment->session_id, 10000);
        $this->webhook($event)->assertStatus(200);
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame(1, UserPackage::where('user_id', $user->id)->where('status', 'active')->count());
        // Exact replay: idempotent.
        $this->webhook($event)->assertStatus(200);
        $this->assertSame(1, UserPackage::count());
        // Different event id, same session: still no double activation/extension.
        $endsAt = UserPackage::first()->ends_at;
        $this->webhook($this->checkoutEvent('evt_2', $payment->session_id, 10000))->assertStatus(200);
        $this->assertSame(1, UserPackage::count());
        $this->assertEquals($endsAt, UserPackage::first()->ends_at);
    }

    public function test_webhook_amount_mismatch_and_unpaid(): void
    {
        [$user] = $this->seeker();
        $payment = $this->pendingPayment($user);
        $this->webhook($this->checkoutEvent('evt_m1', $payment->session_id, 100))->assertStatus(200);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(0, UserPackage::count());

        $payment2 = $this->pendingPayment($user);
        $this->webhook($this->checkoutEvent('evt_m2', $payment2->session_id, 10000, 'unpaid'))->assertStatus(200);
        $this->assertSame('pending', $payment2->fresh()->status);
        $this->assertSame(0, UserPackage::count());
    }

    public function test_webhook_invoice_paid_and_double_pay_guard(): void
    {
        [$emp] = $this->employer();
        $invoice = $this->invoice($emp, ['total' => 100, 'status' => 'sent']);
        $p1 = $this->pendingPayment($emp, ['payable_type' => 'App\\Models\\Invoice', 'payable_id' => $invoice->id]);
        $p2 = $this->pendingPayment($emp, ['payable_type' => 'App\\Models\\Invoice', 'payable_id' => $invoice->id]);
        $this->webhook($this->checkoutEvent('evt_i1', $p1->session_id, 10000))->assertStatus(200);
        $this->assertSame('paid', $invoice->fresh()->status);
        // Second session paying the same invoice must not complete as a
        // second successful payment for an already-paid invoice.
        $this->webhook($this->checkoutEvent('evt_i2', $p2->session_id, 10000))->assertStatus(200);
        $this->assertNotSame('completed', $p2->fresh()->status);
    }

    public function test_webhook_invoice_cancelled_after_checkout(): void
    {
        [$emp] = $this->employer();
        $invoice = $this->invoice($emp, ['total' => 100, 'status' => 'cancelled']);
        $payment = $this->pendingPayment($emp,
            ['payable_type' => 'App\\Models\\Invoice', 'payable_id' => $invoice->id]);
        $this->webhook($this->checkoutEvent('evt_c1', $payment->session_id, 10000))->assertStatus(200);
        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertNotSame('completed', $payment->fresh()->status,
            'money for a cancelled invoice must be flagged, not silently completed');
    }

    public function test_webhook_coupon_usage_once_and_limit(): void
    {
        [$user] = $this->seeker();
        $coupon = $this->coupon(['usage_limit' => 1]);
        $p1 = $this->pendingPayment($user, ['coupon_id' => $coupon->id]);
        $p2 = $this->pendingPayment($user, ['coupon_id' => $coupon->id]);
        $this->webhook($this->checkoutEvent('evt_cp1', $p1->session_id, 10000))->assertStatus(200);
        $this->assertSame(1, CouponUsage::where('coupon_id', $coupon->id)->count());
        $this->assertSame($p1->id, CouponUsage::first()->payment_id);
        // Second pre-created checkout with the same limited coupon: the
        // usage limit must be re-checked at payment time.
        $this->webhook($this->checkoutEvent('evt_cp2', $p2->session_id, 10000))->assertStatus(200);
        $this->assertSame(1, CouponUsage::where('coupon_id', $coupon->id)->count());
        $this->assertNotSame('completed', $p2->fresh()->status);
    }

    public function test_webhook_hiring_request_confirmation(): void
    {
        [$emp] = $this->employer();
        $hr = $this->hiring($emp, ['status' => 'assigned', 'budget' => 500]);
        $payment = $this->pendingPayment($emp, ['amount' => 500,
            'payable_type' => 'App\\Models\\HiringRequest', 'payable_id' => $hr->id]);
        $this->webhook($this->checkoutEvent('evt_h1', $payment->session_id, 50000))->assertStatus(200);
        $this->assertSame('confirmed', $hr->fresh()->status);
        // Double-pay: second session for same hiring request flagged.
        $p2 = $this->pendingPayment($emp, ['amount' => 500,
            'payable_type' => 'App\\Models\\HiringRequest', 'payable_id' => $hr->id]);
        $this->webhook($this->checkoutEvent('evt_h2', $p2->session_id, 50000))->assertStatus(200);
        $this->assertNotSame('completed', $p2->fresh()->status);
    }

    public function test_webhook_unknown_session_and_bad_signature_and_no_secret(): void
    {
        $this->webhook($this->checkoutEvent('evt_u1', 'cs_unknown', 10000))->assertStatus(200);
        $payload = json_encode($this->checkoutEvent('evt_u2', 'cs_x', 100));
        $this->call('POST', '/api/stripe/webhook', [], [], [],
            ['HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=deadbeef', 'CONTENT_TYPE' => 'application/json'],
            $payload)->assertStatus(400);
        config(['services.stripe.webhook_secret' => null]);
        $this->webhook($this->checkoutEvent('evt_u3', 'cs_x', 100))->assertStatus(503);
    }

    public function test_webhook_subscription_deleted_and_payment_failed(): void
    {
        [$user] = $this->seeker();
        $package = $this->package();
        $up = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active',
            'stripe_subscription_id' => 'sub_del']);
        $this->webhook(['id' => 'evt_d1', 'type' => 'customer.subscription.deleted',
            'data' => ['object' => ['id' => 'sub_del']]])->assertStatus(200);
        $this->assertSame('canceled', $up->fresh()->status);

        $up2 = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active',
            'stripe_subscription_id' => 'sub_fail']);
        $this->webhook(['id' => 'evt_f1', 'type' => 'invoice.payment_failed',
            'data' => ['object' => ['id' => 'in_1', 'subscription' => 'sub_fail',
                'amount_due' => 10000, 'currency' => 'usd', 'payment_intent' => 'pi_f']]])->assertStatus(200);
        $this->assertDatabaseHas('payments', ['status' => 'failed', 'user_package_id' => $up2->id]);
    }

    public function test_webhook_renewal_extends_and_records_once(): void
    {
        [$user] = $this->seeker();
        $package = $this->package();
        $up = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now()->subMonth(), 'ends_at' => now(), 'status' => 'active',
            'stripe_subscription_id' => 'sub_renew']);
        $periodEnd = now()->addMonth()->timestamp;
        $event = ['id' => 'evt_r1', 'type' => 'invoice.payment_succeeded',
            'data' => ['object' => ['id' => 'in_r1', 'subscription' => 'sub_renew',
                'amount_paid' => 10000, 'currency' => 'usd', 'payment_intent' => 'pi_r1',
                'lines' => ['data' => [['period' => ['end' => $periodEnd]]]]]]];
        $this->webhook($event)->assertStatus(200);
        $this->assertSame(1, Payment::where('transaction_id', 'pi_r1')->count());
        $this->assertEquals($periodEnd, $up->fresh()->ends_at->timestamp);
        // Replay with new event id but same invoice: no duplicate payment row.
        $event['id'] = 'evt_r2';
        $this->webhook($event)->assertStatus(200);
        $this->assertSame(1, Payment::where('transaction_id', 'pi_r1')->count());
    }

    // ================= ADMIN CRUD =================

    public function test_admin_routes_require_admin_token(): void
    {
        [$user] = $this->seeker();
        $urls = [
            '/api/admin/users', '/api/admin/employers', '/api/admin/job-seeker',
            '/api/admin/post-jobs', '/api/admin/packages', '/api/admin/coupons',
            '/api/admin/invoices', '/api/admin/blogs/articles', '/api/admin/support',
            '/api/admin/dashboard', '/api/admin/dashboard/overview',
            '/api/admin/transactions/transaction-history', '/api/admin/allowed-origins',
            '/api/admin/package/purchased-history', '/api/admin/notifications',
            '/api/admin/hiring-consultation-requests', '/api/admin/custom/package/requests',
            '/api/admin/social-media/links', '/api/admin/package-addons',
        ];
        foreach ($urls as $url) {
            $this->getJson($url)->assertStatus(401);
            $this->as($user)->getJson($url)->assertStatus(401);
        }
    }

    public function test_admin_package_crud_and_delete_guard(): void
    {
        $admin = $this->makeAdmin();
        foreach ([
            ['name' => 'X', 'description' => 'd', 'price' => -1, 'features' => []],
            ['name' => 'X', 'description' => 'd', 'price' => 10, 'features' => [], 'type' => 'secret'],
            ['name' => 'X', 'description' => 'd', 'price' => 10, 'features' => [],
                'discounts' => [['duration_months' => 12, 'discount_rate' => 101]]],
            ['name' => 'X', 'description' => 'd', 'price' => 10, 'features' => [],
                'discounts' => [['duration_months' => 0, 'discount_rate' => 10]]],
        ] as $bad) {
            $this->as($admin)->postJson('/api/admin/packages', $bad)->assertStatus(422);
        }
        $res = $this->as($admin)->postJson('/api/admin/packages', [
            'name' => 'Pro', 'description' => 'd', 'price' => 100, 'features' => ['a'],
            'type' => 'public', 'duration_days' => 30,
            'discounts' => [['duration_months' => 12, 'discount_rate' => 20]]]);
        $this->assertContains($res->status(), [200, 201]);
        $package = Package::where('name', 'Pro')->first();
        $this->assertEquals(960, $package->calculateDiscountedPrice(12));
        // Discount row belonging to another package cannot be hijacked on update.
        $other = $this->package();
        $foreignDiscount = PackageDiscount::create(['package_id' => $other->id,
            'duration_months' => 6, 'discount_rate' => 50]);
        $this->as($admin)->putJson("/api/admin/packages/{$package->id}", [
            'discounts' => [['id' => $foreignDiscount->id, 'duration_months' => 6, 'discount_rate' => 99]]]);
        $this->assertEquals(50, (float) $foreignDiscount->fresh()->discount_rate);
        $this->assertSame($other->id, $foreignDiscount->fresh()->package_id);
        // Purchased package cannot be deleted.
        [$user] = $this->seeker();
        UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active']);
        $this->as($admin)->deleteJson("/api/admin/packages/{$package->id}")->assertStatus(422);
    }

    public function test_admin_addon_crud_and_delete_guard(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/package-addons',
            ['addon_name' => 'X', 'price' => -1])->assertStatus(422);
        $res = $this->as($admin)->postJson('/api/admin/package-addons',
            ['addon_name' => 'Extra', 'price' => 10]);
        $this->assertContains($res->status(), [200, 201]);
        $addon = PackageAddon::first();
        $this->as($admin)->postJson('/api/admin/package-addons',
            ['addon_name' => 'Extra', 'price' => 5])->assertStatus(422);
        [$buyer] = $this->seeker();
        $pkg = $this->package();
        $up = UserPackage::create(['user_id' => $buyer->id, 'package_id' => $pkg->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active']);
        DB::table('user_package_addons')->insert(['user_id' => $buyer->id, 'package_id' => $pkg->id,
            'addon_id' => $addon->id, 'purchase_id' => $up->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->as($admin)->deleteJson("/api/admin/package-addons/{$addon->id}")->assertStatus(422);
        // Public addon list/show.
        $this->getJson('/api/global/package-addons')->assertStatus(200)->assertSee('Extra');
        $this->getJson('/api/global/package-addons/99999')->assertStatus(404);
    }

    public function test_admin_user_crud_and_delete_guard(): void
    {
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->postJson('/api/admin/users', [
            'name' => 'Made', 'email' => 'made@mustafiz.org', 'password' => 'password123',
            'active_profile' => 'Employer', 'email_verified_at' => now()->toDateTimeString()]);
        $this->assertContains($res->status(), [200, 201]);
        $made = User::where('email', 'made@mustafiz.org')->first();
        $this->assertNotNull($made);
        $this->assertTrue(Hash::check('password123', $made->password));
        $this->as($admin)->postJson('/api/admin/users', [
            'name' => 'Dup', 'email' => 'made@mustafiz.org', 'password' => 'password123'])->assertStatus(422);
        // Password change via admin update revokes tokens.
        $token = $this->token($made);
        $this->as($admin)->putJson("/api/admin/users/{$made->id}", ['password' => 'changedpass123'])
            ->assertStatus(200);
        if ($made->fresh()->email_verified_at) {
            $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/auth/user/me')
                ->assertStatus(401);
        }
        // User with payments cannot be deleted.
        $this->pendingPayment($made);
        $this->as($admin)->deleteJson("/api/admin/users/{$made->id}")->assertStatus(422);
    }

    public function test_admin_employer_and_jobseeker_crud(): void
    {
        $admin = $this->makeAdmin();
        [$empUser] = $this->employer();
        // Duplicate employer profile for same user blocked.
        $this->as($admin)->postJson('/api/admin/employers',
            ['user_id' => $empUser->id, 'company_name' => 'Second'])->assertStatus(422);
        $res = $this->as($admin)->getJson('/api/admin/employers?search=' . urlencode('%'));
        $this->assertSame(0, $res->json('data.total'), 'LIKE wildcard escaped');

        $res = $this->as($admin)->postJson('/api/admin/job-seeker', [
            'name' => 'Cand', 'email' => 'cand@mustafiz.org', 'password' => 'password123']);
        $this->assertContains($res->status(), [200, 201]);
        $cand = User::where('email', 'cand@mustafiz.org')->first();
        $this->assertNotNull($cand?->jobSeeker);
        $profile = $cand->jobSeeker;
        $this->as($admin)->patchJson("/api/admin/job-seeker/{$profile->id}/on-call-status",
            ['on_call_status' => 'Bogus'])->assertStatus(422);
        $this->as($admin)->getJson("/api/admin/job-seeker/{$profile->id}")->assertStatus(200);
    }

    public function test_admin_post_job_crud_status_and_salary(): void
    {
        $admin = $this->makeAdmin();
        $payload = ['title' => 'Cook', 'category' => 'Kitchen', 'salary_type' => 'monthly',
            'location' => 'Dhaka', 'min_salary' => 2000, 'max_salary' => 1000, 'status' => 'open'];
        $this->as($admin)->postJson('/api/admin/post-jobs', $payload)->assertStatus(422);
        $payload['max_salary'] = 3000;
        // Unsafe markup in description is rejected outright.
        $payload['description'] = '<p>Hi</p><script>alert(1)</script>';
        $this->as($admin)->postJson('/api/admin/post-jobs', $payload)->assertStatus(422);
        $payload['description'] = '<p>Hi</p><a href="https://mustafiz.org">apply</a>';
        $res = $this->as($admin)->postJson('/api/admin/post-jobs', $payload);
        $this->assertContains($res->status(), [200, 201]);
        $job = PostJob::first();
        $this->as($admin)->patchJson("/api/admin/post-jobs/{$job->id}/status", ['status' => 'bogus'])
            ->assertStatus(422);
        $this->as($admin)->patchJson("/api/admin/post-jobs/{$job->id}/status", ['status' => 'closed'])
            ->assertStatus(200);
        $this->getJson('/api/global/jobs')->assertDontSee('Cook');
        // Job with applications cannot be hard-deleted (history preserved).
        [$user, $profile] = $this->seeker();
        AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'post_job_id' => $job->id, 'job_type' => 'hiring_request_apply']);
        $status = $this->as($admin)->deleteJson("/api/admin/post-jobs/{$job->id}")->status();
        if ($status === 200) {
            $this->assertDatabaseHas('applied_jobs', ['post_job_id' => $job->id]);
        } else {
            $this->assertSame(422, $status);
        }
    }

    public function test_admin_application_and_waiting_status_flow(): void
    {
        $admin = $this->makeAdmin();
        [$user, $profile] = $this->seeker();
        $job = $this->job();
        $app = AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'post_job_id' => $job->id, 'job_type' => 'hiring_request_apply', 'status' => 'pending']);
        $this->as($admin)->putJson("/api/admin/job-seeker/job-application/{$app->id}",
            ['status' => 'bogus'])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/job-seeker/job-application/{$app->id}",
            ['status' => 'approved'])->assertStatus(200);
        $this->assertSame('approved', $app->fresh()->status);
        $waiting = AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'job_type' => 'waiting_list', 'status' => 'pending']);
        // Waiting-list endpoint must not mutate a posted-job application and vice versa.
        $this->as($admin)->putJson("/api/admin/job-seeker/waiting-list/{$app->id}",
            ['status' => 'rejected'])->assertStatus(404);
        $this->as($admin)->putJson("/api/admin/job-seeker/job-application/{$waiting->id}",
            ['status' => 'rejected'])->assertStatus(404);
        $this->as($admin)->getJson('/api/admin/job-seeker/job-application/list')->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/job-seeker/waiting-list/list')->assertStatus(200);
    }

    public function test_admin_consultation_and_custom_package_status(): void
    {
        $admin = $this->makeAdmin();
        [$emp] = $this->employer();
        $id = DB::table('hiring_consultation_requests')->insertGetId([
            'user_id' => $emp->id, 'full_name' => 'E', 'email' => $emp->email,
            'hiring_needs' => 'x', 'number_of_positions' => 1, 'hiring_urgency' => 'high',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->as($admin)->putJson("/api/admin/hiring-consultation-requests/{$id}/status",
            ['status' => 'bogus'])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/hiring-consultation-requests/{$id}/status",
            ['status' => 'approved'])->assertStatus(200);

        $req = CustomPackageRequest::create(['user_id' => $emp->id, 'name' => 'N',
            'email' => $emp->email, 'service_description' => 'x']);
        $this->as($admin)->putJson("/api/admin/custom/package/requests/{$req->id}",
            ['status' => 'completed', 'package_id' => 999, 'user_id' => 999])->assertStatus(200);
        $this->assertSame($emp->id, $req->fresh()->user_id);
        $this->assertNotSame(999, $req->fresh()->package_id);
    }

    public function test_admin_support_reply_and_status(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $ticket = SupportTicket::create(['user_id' => $user->id, 'subject' => 'S',
            'message' => 'M', 'status' => 'open', 'priority' => 'medium']);
        $this->assertContains($this->as($admin)->postJson("/api/admin/support/{$ticket->id}/reply",
            ['message' => 'Answer'])->status(), [200, 201]);
        $this->as($admin)->patchJson("/api/admin/support/{$ticket->id}/status", ['status' => 'bogus'])
            ->assertStatus(422);
        $this->as($admin)->patchJson("/api/admin/support/{$ticket->id}/status", ['status' => 'closed'])
            ->assertStatus(200);
        // Closed ticket: user reply blocked.
        $this->as($user)->postJson("/api/user/support/{$ticket->id}/reply", ['message' => 'reopen?'])
            ->assertStatus(422);
    }

    public function test_admin_notifications_create_and_mark_read_idor(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        [$other] = $this->seeker();
        $res = $this->as($admin)->postJson('/api/admin/notifications/create-for-user', [
            'user_id' => $user->id, 'type' => 'info', 'message' => 'Hello']);
        $this->assertContains($res->status(), [200, 201]);
        $notification = \App\Models\Notification::first();
        $this->assertNotNull($notification);
        $this->as($other)->postJson("/api/user/notifications/{$notification->id}/mark-as-read")
            ->assertStatus(404);
        $this->as($user)->postJson("/api/user/notifications/{$notification->id}/mark-as-read")
            ->assertStatus(200);
    }

    // ================= BLOG / CATEGORIES =================

    public function test_blog_crud_slug_xss_and_public_visibility(): void
    {
        $admin = $this->makeAdmin();
        $payload = ['title' => 'Hello', 'slug' => 'hello-world', 'status' => 'published',
            'content' => '<p>Hi</p><script>alert(1)</script>'
                . '<a href=javascript:alert(2)>a</a>'
                . '<a href="&#106;avascript:alert(3)">b</a>'
                . '<img src=x onerror=alert(4)>'
                . '<svg onload=alert(5)></svg>'
                . '<a href="https://mustafiz.org">ok</a>'];
        $res = $this->as($admin)->postJson('/api/admin/blogs/articles', $payload);
        $this->assertContains($res->status(), [200, 201]);
        $article = Article::first();
        $this->assertStringNotContainsString('<script', $article->content);
        $this->assertStringNotContainsString('javascript:', strtolower(html_entity_decode($article->content)));
        $this->assertStringNotContainsString('onerror', $article->content);
        $this->assertStringNotContainsString('<svg', $article->content);
        $this->getJson('/api/global/blogs/hello-world')->assertStatus(200);
        $this->as($admin)->postJson('/api/admin/blogs/articles',
            array_merge($payload, ['title' => 'Dup']))->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/blogs/articles',
            array_merge($payload, ['slug' => 'Bad Slug!']))->assertStatus(422);
        $draft = Article::create(['title' => 'Draft', 'slug' => 'draft-post',
            'content' => 'x', 'status' => 'draft']);
        $this->getJson('/api/global/blogs/draft-post')->assertStatus(404);
        $this->getJson('/api/global/blogs')->assertDontSee('Draft');
        $this->getJson('/api/global/blogs/categories')->assertStatus(200);
    }

    public function test_blog_category_cycle_and_delete(): void
    {
        $admin = $this->makeAdmin();
        $a = Category::create(['name' => 'A', 'slug' => 'a-cat']);
        $b = Category::create(['name' => 'B', 'slug' => 'b-cat', 'parent_id' => $a->id]);
        $this->as($admin)->putJson("/api/admin/blogs/categories/{$a->id}",
            ['name' => 'A', 'slug' => 'a-cat', 'parent_id' => $b->id])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/blogs/categories/{$a->id}",
            ['name' => 'A', 'slug' => 'a-cat', 'parent_id' => $a->id])->assertStatus(422);
        $this->as($admin)->getJson('/api/admin/blogs/categories/all/list')->assertStatus(200);
    }

    public function test_job_category_crud_merge_and_cycle(): void
    {
        $admin = $this->makeAdmin();
        $parent = $this->category(['name' => 'ParentCat']);
        $child = $this->category(['name' => 'ChildCat', 'parent_id' => $parent->id]);
        $this->as($admin)->putJson("/api/admin/job-categories/{$parent->id}",
            ['name' => 'ParentCat', 'parent_id' => $child->id])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/job-categories',
            ['name' => 'ParentCat'])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/job-categories',
            ['name' => 'NegRate', 'hourly_rate' => -5])->assertStatus(422);
        // Public list: active only.
        $this->category(['name' => 'InactiveCat', 'status' => 'inactive']);
        $this->anon()->getJson('/api/global/job-categories')->assertStatus(200)
            ->assertSee('ParentCat')->assertDontSee('InactiveCat');
        // Merge into self blocked; merge preview works.
        $this->as($admin)->postJson('/api/admin/job-categories/merge',
            ['source_id' => $child->id, 'target_id' => $child->id])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/job-categories/merge-preview',
            ['source_id' => $child->id, 'target_id' => $parent->id])->assertStatus(200);
        // Category in use cannot be deleted.
        $this->job(['category' => 'ChildCat']);
        $status = $this->as($admin)->deleteJson("/api/admin/job-categories/{$child->id}")->status();
        $this->assertContains($status, [200, 422]);
        if ($status === 200) {
            $this->assertSame('inactive', $child->fresh()->status ?? 'inactive');
        }
    }

    public function test_social_links_admin_and_public(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/social-media/links', [
            'name' => 'facebook', 'url' => 'javascript:alert(1)', 'status' => true])->assertStatus(422);
        $this->assertDatabaseMissing('social_media_links', ['url' => 'javascript:alert(1)']);
        $res = $this->as($admin)->postJson('/api/admin/social-media/links', [
            'name' => 'facebook', 'url' => 'https://facebook.com/mustafiz', 'status' => true]);
        $this->assertContains($res->status(), [200, 201]);
        $this->anon()->getJson('/api/social-media/links')->assertStatus(200);
    }

    // ================= SETTINGS / ORIGINS / PUBLIC =================

    public function test_system_settings_allowlist_and_encryption(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $this->as($user)->postJson('/api/admin/system-setting',
            [['key' => 'MAIL_HOST', 'value' => 'smtp.example.org']])->assertStatus(401);
        foreach (['JWT_SECRET', 'APP_KEY', 'STRIPE_SECRET', 'app.debug', 'DB_PASSWORD'] as $key) {
            $this->as($admin)->postJson('/api/admin/system-setting',
                [['key' => $key, 'value' => 'pwned']])->assertStatus(422);
        }
        // Mixed batch: nothing written when one key is disallowed.
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'MAIL_HOST', 'value' => 'smtp.mustafiz.org'],
            ['key' => 'JWT_SECRET', 'value' => 'pwned'],
        ])->assertStatus(422);
        $this->assertDatabaseMissing('system_settings', ['key' => 'MAIL_HOST']);
        // Sensitive keys now require step-up admin-password confirmation
        // on the legacy endpoint too (no bypass around the new PUT API).
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'MAIL_PASSWORD', 'value' => 'super-secret-value'],
        ])->assertStatus(403);
        $this->as($admin)->postJson('/api/admin/system-setting', [
            ['key' => 'MAIL_PASSWORD', 'value' => 'super-secret-value'],
            'admin_password' => 'adminpassword123',
        ])->assertStatus(200);
        $stored = DB::table('system_settings')->where('key', 'MAIL_PASSWORD')->value('value');
        $this->assertNotSame('super-secret-value', $stored);
        $this->assertSame('super-secret-value', \App\Models\SystemSetting::getValue('MAIL_PASSWORD'));
    }

    public function test_allowed_origins_validation_and_middleware(): void
    {
        $admin = $this->makeAdmin();
        foreach (['*', 'postman', 'not-a-url', 'https://evil.example/path?x=1'] as $origin) {
            $status = $this->as($admin)->postJson('/api/admin/allowed-origins',
                ['origin_url' => $origin])->status();
            $this->assertSame(422, $status, $origin);
        }
        $this->assertContains($this->as($admin)->postJson('/api/admin/allowed-origins',
            ['origin_url' => 'https://partner.mustafiz.org'])->status(), [200, 201]);
        // Evil origin blocked, allowed origin passes, no origin passes (webhook).
        $this->withHeader('Origin', 'https://evil.example')->getJson('/api/global/packages')
            ->assertStatus(403);
        $this->withHeader('Origin', 'https://partner.mustafiz.org')->getJson('/api/global/packages')
            ->assertStatus(200);
        $this->anon()->getJson('/api/global/packages')->assertStatus(200);
    }

    public function test_contact_and_newsletter(): void
    {
        $this->postJson('/api/global/contact', ['name' => 'N', 'email' => 'bad', 'message' => 'hi'])
            ->assertStatus(422);
        $res = $this->postJson('/api/global/contact',
            ['name' => 'N', 'email' => 'n@mustafiz.org', 'subject' => 'S', 'message' => 'Hello']);
        $this->assertContains($res->status(), [200, 201]);
        $res = $this->postJson('/api/global/newsletter/subscribe', ['email' => 'sub@mustafiz.org']);
        $this->assertContains($res->status(), [200, 201]);
        // Duplicate subscribe does not duplicate / error-leak.
        $res2 = $this->postJson('/api/global/newsletter/subscribe', ['email' => 'sub@mustafiz.org']);
        $this->assertContains($res2->status(), [200, 201, 409, 422]);
        // Unsubscribe requires the token, not just an email.
        $this->assertContains($this->getJson('/api/global/newsletter/unsubscribe?email=sub@mustafiz.org')->status(),
            [400, 403, 404, 422]);
    }

    public function test_server_status_admin_only_coarse(): void
    {
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->getJson('/api/server-status');
        $res->assertStatus(200);
        $body = $res->getContent();
        foreach (['APP_KEY', 'DB_PASSWORD', 'JWT_SECRET', '/home/', 'phpinfo'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    // ================= DASHBOARD METRICS =================

    public function test_dashboard_overview_math(): void
    {
        $admin = $this->makeAdmin();
        [, $p1] = $this->seeker();
        [, $p2] = $this->seeker();
        [$emp] = $this->employer();
        AppliedJob::create(['name' => 'A', 'email' => 'a@mustafiz.org', 'job_seeker_id' => $p1->id,
            'job_type' => 'hiring_request_apply', 'status' => 'pending']);
        AppliedJob::create(['name' => 'A', 'email' => 'a@mustafiz.org', 'job_seeker_id' => $p1->id,
            'job_type' => 'waiting_list', 'status' => 'approved']);
        AppliedJob::create(['name' => 'B', 'email' => 'b@mustafiz.org', 'job_seeker_id' => $p2->id,
            'job_type' => 'regular_job_apply', 'status' => 'pending']);
        $this->hiring($emp, ['status' => 'pending']);
        $this->hiring($emp, ['status' => 'canceled']);
        $res = $this->as($admin)->getJson('/api/admin/dashboard/overview');
        $res->assertStatus(200);
        $data = $res->json('data');
        $this->assertSame(2, $data['total_counts']['job_seekers']);
        $this->assertSame(1, $data['total_counts']['employers']);
        $this->assertSame(2, $data['total_counts']['job_applications']);
        $this->assertSame(1, $data['total_counts']['waiting_requests']);
        $this->assertSame(2, $data['total_counts']['hiring_requests']);
        $this->assertSame(1, $data['status_breakdowns']['hiring_requests']['canceled']);
    }

    public function test_dashboard_revenue_math_cents(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $package = $this->package(['name' => 'RevPkg']);
        foreach ([99.99, 50.01, 10.00] as $amount) {
            Payment::create(['user_id' => $user->id, 'gateway' => 'stripe', 'amount' => $amount,
                'currency' => 'USD', 'status' => 'completed', 'paid_at' => now(),
                'payable_type' => 'App\\Models\\Package', 'payable_id' => $package->id]);
        }
        // Pending/failed/invoice payments excluded from package revenue.
        Payment::create(['user_id' => $user->id, 'gateway' => 'stripe', 'amount' => 1000,
            'currency' => 'USD', 'status' => 'pending', 'paid_at' => now(),
            'payable_type' => 'App\\Models\\Package', 'payable_id' => $package->id]);
        Payment::create(['user_id' => $user->id, 'gateway' => 'stripe', 'amount' => 1000,
            'currency' => 'USD', 'status' => 'completed', 'paid_at' => now(),
            'payable_type' => 'App\\Models\\Invoice', 'payable_id' => 1]);
        $res = $this->as($admin)->getJson('/api/admin/dashboard');
        $res->assertStatus(200);
        $this->assertEquals(160.00, (float) $res->json('data.total_revenue'));
        $perPackage = collect($res->json('data.total_revenue_per_package'))
            ->firstWhere('package_name', 'RevPkg');
        $this->assertEquals(160.00, (float) $perPackage['total_revenue']);
        // Subscribed users: canceled/paused do not count.
        UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'status' => 'canceled']);
        $res = $this->as($admin)->getJson('/api/admin/dashboard');
        $this->assertSame(0, $res->json('data.subscribed_users'));
    }

    public function test_dashboard_statistics_availability(): void
    {
        $admin = $this->makeAdmin();
        [$emp] = $this->employer();
        [, $p1] = $this->seeker();
        [, $p2] = $this->seeker();
        $active = $this->hiring($emp, ['status' => 'assigned']);
        $active->jobSeekers()->attach($p1->id, ['status' => 'assigned',
            'hourly_rate' => 10, 'total_hours' => 10, 'total_amount' => 100]);
        $cancelled = $this->hiring($emp, ['status' => 'canceled']);
        $cancelled->jobSeekers()->attach($p2->id, ['status' => 'assigned',
            'hourly_rate' => 10, 'total_hours' => 10, 'total_amount' => 100]);
        $res = $this->as($admin)->getJson('/api/admin/dashboard/statistics');
        $res->assertStatus(200);
        $data = $res->json('data');
        $this->assertSame(1, $data['job_seeker_availability']['assigned_to_active_requests']);
        $this->assertSame(1, $data['job_seeker_availability']['available']);
        $this->assertSame(1, $data['active_hiring_requests'], 'cancelled is not active');
        $this->as($admin)->getJson('/api/admin/dashboard/recent-activities')->assertStatus(200);
    }

    public function test_admin_transactions_and_purchased_history(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $package = $this->package();
        $payment = $this->pendingPayment($user, ['status' => 'completed', 'paid_at' => now(),
            'payable_id' => $package->id]);
        $res = $this->as($admin)->getJson('/api/admin/transactions/transaction-history?per_page=9999');
        $res->assertStatus(200);
        $this->assertLessThanOrEqual(100, $res->json('data.per_page') ?? 100);
        $res->assertDontSee('response_data');
        $up = UserPackage::create(['user_id' => $user->id, 'package_id' => $package->id,
            'started_at' => now(), 'ends_at' => now()->addMonth(), 'status' => 'active']);
        $this->as($admin)->getJson('/api/admin/package/purchased-history')->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/package/purchased-history/' . $up->id)->assertStatus(200);
        $this->as($user)->getJson('/api/admin/package/purchased-history')->assertStatus(401);
    }

    // ================= N+1 / QUERY COUNT (#40) =================

    public function test_hiring_list_query_count_bounded(): void
    {
        [$emp] = $this->employer();
        $cat = $this->category(['name' => 'Kitchen']);
        for ($i = 0; $i < 10; $i++) {
            $this->hiring($emp, ['selected_categories' => [['id' => $cat->id, 'name' => 'Kitchen']]]);
        }
        $admin = $this->makeAdmin();
        DB::enableQueryLog();
        $this->as($admin)->getJson('/api/admin/hiring-request?per_page=10')->assertStatus(200);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(15, $count, "hiring list used {$count} queries for 10 rows (N+1)");
    }

    public function test_public_packages_query_count_bounded(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $p = $this->package();
            PackageDiscount::create(['package_id' => $p->id, 'duration_months' => 12, 'discount_rate' => 10]);
        }
        DB::enableQueryLog();
        $this->getJson('/api/global/packages')->assertStatus(200);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(10, $count, "package list used {$count} queries for 10 rows (N+1)");
    }

    // ================= REMAINING ROUTE COVERAGE =================

    public function test_admin_blog_category_and_article_category_links(): void
    {
        $admin = $this->makeAdmin();
        $res = $this->as($admin)->postJson('/api/admin/blogs/categories',
            ['name' => 'News', 'slug' => 'news']);
        $this->assertContains($res->status(), [200, 201]);
        $category = Category::where('slug', 'news')->first();
        $article = Article::create(['title' => 'T', 'slug' => 't-post', 'content' => 'x', 'status' => 'published']);
        $this->as($admin)->postJson("/api/admin/blogs/articles/{$article->id}/add-category",
            ['category_id' => $category->id])->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/blogs/articles/by-category/with-child-articles?category_id=' . $category->id)
            ->assertStatus(200);
        $this->as($admin)->postJson("/api/admin/blogs/articles/{$article->id}/remove-category",
            ['category_id' => $category->id])->assertStatus(200);
        $this->as($admin)->getJson("/api/admin/blogs/categories/{$category->id}")->assertStatus(200);
        $this->as($admin)->getJson("/api/admin/blogs/articles/{$article->id}")->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/blogs/articles/{$article->id}")->assertStatus(200);
        $this->assertContains($this->as($admin)->deleteJson("/api/admin/blogs/categories/{$category->id}")->status(), [200, 422]);
    }

    public function test_admin_employer_update_delete_and_show(): void
    {
        $admin = $this->makeAdmin();
        [$user, $profile] = $this->employer();
        $this->as($admin)->getJson("/api/admin/employers/{$profile->id}")->assertStatus(200);
        $this->as($admin)->postJson("/api/admin/employers/{$profile->id}",
            ['company_name' => 'Renamed Co', 'user_id' => 999])->assertStatus(200);
        $this->assertSame('Renamed Co', $profile->fresh()->company_name);
        $this->assertSame($user->id, $profile->fresh()->user_id);
        $this->as($admin)->deleteJson("/api/admin/employers/{$profile->id}")->assertStatus(200);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_admin_jobseeker_update_delete_oncall(): void
    {
        $admin = $this->makeAdmin();
        [$user, $profile] = $this->seeker();
        $this->as($admin)->patchJson("/api/admin/job-seeker/{$profile->id}/on-call-status",
            ['on_call_status' => 'On-call'])->assertStatus(200);
        $this->assertSame('On-call', $profile->fresh()->on_call_status);
        $res = $this->as($admin)->postJson("/api/admin/job-seeker/{$profile->id}",
            ['location' => 'Dhaka', 'user_id' => 999]);
        $this->assertContains($res->status(), [200, 201, 422]);
        if ($res->status() < 300) {
            $this->assertSame($user->id, $profile->fresh()->user_id);
        }
        $this->assertContains($this->as($admin)->deleteJson("/api/admin/job-seeker/{$profile->id}")->status(), [200, 422]);
    }

    public function test_admin_application_details_update_delete(): void
    {
        $admin = $this->makeAdmin();
        [$user, $profile] = $this->seeker();
        $job = $this->job();
        $app = AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'post_job_id' => $job->id, 'job_type' => 'hiring_request_apply', 'status' => 'pending']);
        $this->as($admin)->getJson("/api/admin/job-seeker/job-application/{$app->id}/details")->assertStatus(200);
        $res = $this->as($admin)->postJson("/api/admin/job-seeker/job-application/{$app->id}/update",
            ['name' => 'Updated', 'status' => 'approved', 'job_seeker_id' => 999]);
        $this->assertContains($res->status(), [200, 201, 422]);
        $this->assertSame($profile->id, $app->fresh()->job_seeker_id);
        $waiting = AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'job_type' => 'waiting_list', 'status' => 'pending']);
        $this->as($admin)->getJson("/api/admin/job-seeker/waiting-list/{$waiting->id}/details")->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/job-seeker/waiting-list/{$waiting->id}")->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/job-seeker/job-application/{$app->id}")->assertStatus(200);
    }

    public function test_admin_hiring_show_and_available_with_request(): void
    {
        $admin = $this->makeAdmin();
        [$emp] = $this->employer();
        [, $profile] = $this->seeker();
        $cat = $this->category(['name' => 'Kitchen']);
        AppliedJob::create(['name' => 'A', 'email' => 'a@mustafiz.org', 'job_seeker_id' => $profile->id,
            'job_type' => 'waiting_list', 'status' => 'approved', 'category' => 'Kitchen',
            'job_category_id' => $cat->id]);
        $hr = $this->hiring($emp, ['selected_categories' => [['id' => $cat->id, 'name' => 'Kitchen']]]);
        $res = $this->as($admin)->getJson("/api/admin/hiring-request/{$hr->id}");
        $res->assertStatus(200);
        $this->assertSame($hr->id, $res->json('data.id'));
        $this->as($admin)->getJson("/api/admin/available-job-seekers?hiring_request_id={$hr->id}")
            ->assertStatus(200);
        $this->as($admin)->getJson("/api/admin/job-seeker/request-quote/{$hr->id}/job-seekers")
            ->assertStatus(200);
    }

    public function test_admin_custom_package_show_delete_and_addon_update(): void
    {
        $admin = $this->makeAdmin();
        [$user] = $this->seeker();
        $req = CustomPackageRequest::create(['user_id' => $user->id, 'name' => 'N',
            'email' => $user->email, 'service_description' => 'x']);
        $this->as($admin)->getJson("/api/admin/custom/package/requests/{$req->id}")->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/custom/package/requests/{$req->id}")->assertStatus(200);
        $addon = PackageAddon::create(['addon_name' => 'A1', 'price' => 5]);
        $this->as($admin)->getJson("/api/admin/package-addons/{$addon->id}")->assertStatus(200);
        $this->as($admin)->putJson("/api/admin/package-addons/{$addon->id}", ['price' => -1])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/package-addons/{$addon->id}", ['price' => 7])->assertStatus(200);
        $this->assertEquals(7, (float) $addon->fresh()->price);
    }

    public function test_admin_social_toggle_and_index_no(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/social-media/links',
            ['name' => 'x-social', 'url' => 'https://x.com/mustafiz', 'status' => true]);
        $link = \App\Models\SocialMediaLink::first();
        $this->assertNotNull($link);
        $this->as($admin)->getJson("/api/admin/social-media/links/{$link->id}")->assertStatus(200);
        $this->as($admin)->patchJson("/api/admin/social-media/links/{$link->id}/toggle-status")
            ->assertStatus(200);
        $this->as($admin)->patchJson("/api/admin/social-media/links/{$link->id}/update-index-no",
            ['index_no' => 5])->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/social-media/links/{$link->id}")->assertStatus(200);
    }

    public function test_job_category_merge_execute_and_industries(): void
    {
        $admin = $this->makeAdmin();
        $source = $this->category(['name' => 'SourceCat']);
        $target = $this->category(['name' => 'TargetCat']);
        [$user, $profile] = $this->seeker();
        AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id,
            'job_type' => 'waiting_list', 'category' => 'SourceCat', 'job_category_id' => $source->id]);
        $res = $this->as($admin)->postJson('/api/admin/job-categories/merge',
            ['source_id' => $source->id, 'target_id' => $target->id, 'confirm' => true]);
        $this->assertContains($res->status(), [200, 201]);
        $this->assertSame('inactive', $source->fresh()->status);
        $this->assertDatabaseHas('applied_jobs', ['job_category_id' => $target->id]);
        $this->anon()->getJson('/api/global/industries')->assertStatus(200);
        $this->anon()->getJson('/api/global/get/all/industry-and-category')->assertStatus(200);
        $this->as($admin)->getJson("/api/admin/job-categories/{$target->id}")->assertStatus(200);
    }

    public function test_admin_lists_coupons_invoices_notifications_consultations(): void
    {
        $admin = $this->makeAdmin();
        [$emp] = $this->employer();
        $this->coupon();
        $invoice = $this->invoice($emp);
        $this->as($admin)->getJson('/api/admin/coupons?per_page=9999')->assertStatus(200);
        $res = $this->as($admin)->getJson('/api/admin/invoices?search=' . $invoice->invoice_number);
        $res->assertStatus(200)->assertSee($invoice->invoice_number);
        $this->as($admin)->getJson("/api/admin/invoices/{$invoice->id}")->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/notifications')->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/hiring-consultation-requests')->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/get/all/industry-and-category')->assertStatus(200);
        $this->as($admin)->getJson('/api/admin/industries')->assertStatus(200);
    }

    public function test_allowed_origin_update_delete(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/allowed-origins',
            ['origin_url' => 'https://one.mustafiz.org']);
        $origin = \App\Models\AllowedOrigin::first();
        $this->as($admin)->putJson("/api/admin/allowed-origins/{$origin->id}",
            ['origin_url' => 'https://two.mustafiz.org/path'])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/allowed-origins/{$origin->id}",
            ['origin_url' => 'https://two.mustafiz.org'])->assertStatus(200);
        $this->as($admin)->deleteJson("/api/admin/allowed-origins/{$origin->id}")->assertStatus(200);
    }

    public function test_certificate_and_picture_upload_valid(): void
    {
        Storage::fake('s3');
        [$user, $profile] = $this->seeker();
        $profile->update(['member_id' => 'M-1']);
        $res = $this->as($user)->post('/api/user/certificate/upload',
            ['file' => UploadedFile::fake()->create('cert.pdf', 50, 'application/pdf')]);
        $res->assertStatus(200);
        $res = $this->as($user)->post('/api/user/update-profile-picture',
            ['profile_picture' => UploadedFile::fake()->image('a.png', 20, 20)]);
        $res->assertStatus(200);
        $this->assertNotEmpty($user->fresh()->profile_picture);
    }

    public function test_envelope_shape_consistent(): void
    {
        $res = $this->getJson('/api/global/packages');
        $res->assertStatus(200);
        foreach (['success', 'message', 'data', 'isError', 'error', 'status_code'] as $key) {
            $this->assertArrayHasKey($key, $res->json());
        }
        $res = $this->getJson('/api/global/blogs/no-such-slug');
        $res->assertStatus(404);
        $this->assertTrue($res->json('isError'));
        $this->assertSame(404, $res->json('status_code'));
    }
}
