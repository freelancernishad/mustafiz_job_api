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
 * Regression tests for the issues fixed after the audit of 2026-12-24.
 * SQLite in-memory; Stripe, Google, mail and S3 are faked.
 */
class AuditFixesTest extends TestCase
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


    private function pendingPayment(User $user, array $attrs = []): Payment
    {
        return Payment::create(array_merge([
            'user_id' => $user->id, 'gateway' => 'stripe', 'amount' => 100, 'currency' => 'USD',
            'status' => 'pending', 'session_id' => 'cs_' . uniqid(),
            'payable_type' => 'App\\Models\\Package', 'payable_id' => $this->package()->id,
            'discount_months' => 1,
        ], $attrs));
    }

    /** Expected safe behaviour. A failure proves the weakness. */
    public function test_google_signin_must_drop_a_password_set_before_verification(): void
    {
        // Someone registers with another person's address and never verifies it.
        $this->makeUser(['email' => 'owner@mustafiz.org', 'email_verified_at' => null]);
        // The real owner later signs in with Google.
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'test-google-client-id', 'email_verified' => 'true']),
            'www.googleapis.com/*' => Http::response(['email' => 'owner@mustafiz.org', 'name' => 'Owner', 'email_verified' => true]),
        ]);
        $this->postJson('/api/auth/user/login', ['access_token' => 'fake', 'active_profile' => 'JobSeeker'])->assertStatus(200);
        // The first password must no longer open the account.
        $res = $this->anon()->postJson('/api/auth/user/login', ['email' => 'owner@mustafiz.org', 'password' => 'password123']);
        $this->assertNotSame(200, $res->status(), 'Old password still opens the account');
    }

    public function test_first_subscription_charge_is_recorded_once(): void
    {
        [$user] = $this->seeker();
        $payment = $this->pendingPayment($user);
        $event = $this->checkoutEvent('evt_s1', $payment->session_id, 10000, 'paid', 'subscription');
        $event['data']['object']['payment_intent'] = null;
        $event['data']['object']['subscription'] = 'sub_first';
        $this->webhook($event)->assertStatus(200);
        $this->webhook(['id' => 'evt_s2', 'type' => 'invoice.payment_succeeded',
            'data' => ['object' => ['id' => 'in_1', 'subscription' => 'sub_first', 'amount_paid' => 10000,
                'currency' => 'usd', 'payment_intent' => 'pi_first', 'billing_reason' => 'subscription_create',
                'lines' => ['data' => [['period' => ['end' => now()->addMonth()->timestamp]]]]]]])->assertStatus(200);
        $this->assertSame(100.0, (float) Payment::where('user_id', $user->id)->where('status', 'completed')->sum('amount'));
    }

    public function test_unpaid_subscription_checkout_does_not_activate(): void
    {
        [$user] = $this->seeker();
        $payment = $this->pendingPayment($user);
        $event = $this->checkoutEvent('evt_u1', $payment->session_id, 10000, 'unpaid', 'subscription');
        $event['data']['object']['subscription'] = 'sub_unpaid';
        $this->webhook($event)->assertStatus(200);
        $this->assertSame(0, UserPackage::where('user_id', $user->id)->where('status', 'active')->count());
    }

    public function test_renewal_is_still_recorded_as_a_second_payment(): void
    {
        [$user] = $this->seeker();
        $payment = $this->pendingPayment($user);
        $event = $this->checkoutEvent('evt_r1', $payment->session_id, 10000, 'paid', 'subscription');
        $event['data']['object'] = array_merge($event['data']['object'],
            ['payment_intent' => null, 'subscription' => 'sub_r', 'invoice' => 'in_r1']);
        $this->webhook($event)->assertStatus(200);
        foreach ([['in_r1', 'subscription_create'], ['in_r2', 'subscription_cycle']] as [$id, $reason]) {
            $this->webhook(['id' => 'evt_' . $id, 'type' => 'invoice.payment_succeeded',
                'data' => ['object' => ['id' => $id, 'subscription' => 'sub_r', 'amount_paid' => 10000, 'currency' => 'usd',
                    'payment_intent' => 'pi_' . $id, 'billing_reason' => $reason,
                    'lines' => ['data' => [['period' => ['end' => now()->addMonth()->timestamp]]]]]]])->assertStatus(200);
        }
        $this->assertSame(2, Payment::where('user_id', $user->id)->where('status', 'completed')->count());
    }

    private function loginFrom(string $ip, string $email, ?string $secret): int
    {
        return $this->withHeaders(array_filter(['X-Visitor-IP' => $ip, 'X-Web-Proxy-Secret' => $secret]))
            ->postJson('/api/auth/user/login', ['email' => $email, 'password' => 'x'])->status();
    }

    public function test_visitors_behind_the_portal_have_separate_login_limits(): void
    {
        config(['services.web_proxy.secret' => 'shared-secret']);
        for ($i = 1; $i <= 10; $i++) {
            $this->loginFrom('203.0.113.1', "a$i@mustafiz.org", 'shared-secret');
        }
        $this->assertSame(429, $this->loginFrom('203.0.113.1', 'b@mustafiz.org', 'shared-secret'));
        $this->assertSame(401, $this->loginFrom('203.0.113.2', 'b@mustafiz.org', 'shared-secret'));
    }

    public function test_visitor_address_is_ignored_without_the_right_secret(): void
    {
        config(['services.web_proxy.secret' => 'shared-secret']);
        for ($i = 1; $i <= 10; $i++) {
            $this->loginFrom("203.0.113.$i", "a$i@mustafiz.org", 'wrong');
        }
        $this->assertSame(429, $this->loginFrom('203.0.113.99', 'b@mustafiz.org', 'wrong'));
    }

    public function test_one_account_is_paused_after_many_failures_from_many_addresses(): void
    {
        config(['services.web_proxy.secret' => 'shared-secret']);
        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(401, $this->loginFrom("203.0.113.$i", 'target@mustafiz.org', 'shared-secret'));
        }
        $this->assertSame(429, $this->loginFrom('203.0.113.200', 'target@mustafiz.org', 'shared-secret'));
        $this->assertSame(401, $this->loginFrom('203.0.113.200', 'other@mustafiz.org', 'shared-secret'));
    }

    public function test_sign_up_answer_does_not_reveal_accounts(): void
    {
        $user = $this->makeUser(['email' => 'known@mustafiz.org']);
        $form = fn ($email) => ['name' => 'N', 'email' => $email, 'password' => 'password999',
            'password_confirmation' => 'password999', 'active_profile' => 'JobSeeker'];
        $known = $this->postJson('/api/auth/user/register', $form('known@mustafiz.org'));
        $new = $this->postJson('/api/auth/user/register', $form('brandnew@mustafiz.org'));
        $this->assertSame($new->status(), $known->status());
        $this->assertSame(str_replace('brandnew', 'known', $new->getContent()), $known->getContent());
        $this->assertTrue(Hash::check('password123', $user->fresh()->password), 'Existing password must not change');
    }

    public function test_google_user_can_delete_account_only_with_own_google_account(): void
    {
        $google = 'someone.else@mustafiz.org';
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['audience' => 'test-google-client-id', 'email_verified' => 'true']),
            'www.googleapis.com/*' => function () use (&$google) {
                return Http::response(['email' => $google, 'email_verified' => true]);
            },
        ]);
        [$user] = $this->seeker(['email' => 'me@mustafiz.org']);
        $this->as($user)->deleteJson('/api/user/delete-account', ['access_token' => 't'])->assertStatus(403);
        $this->as($user)->deleteJson('/api/user/delete-account', [])->assertStatus(422);
        $google = 'Me@mustafiz.org';
        $this->as($user)->deleteJson('/api/user/delete-account', ['access_token' => 't'])->assertStatus(200);
        $this->assertDatabaseMissing('users', ['email' => 'me@mustafiz.org']);
    }

    public function test_contact_confirmation_does_not_repeat_typed_text(): void
    {
        $this->postJson('/api/global/contact', ['name' => 'Spam Name', 'email' => 'stranger@mustafiz.org',
            'message' => 'Unwanted advert text'])->assertStatus(201);
        Mail::assertSent(\App\Mail\MustafizNotificationMail::class, function ($mail) {
            if (!$mail->hasTo('stranger@mustafiz.org')) {
                return false;
            }
            $html = $mail->render();
            return !str_contains($html, 'Unwanted advert') && !str_contains($html, 'Spam Name');
        });
    }

    public function test_private_documents_are_returned_as_signed_links(): void
    {
        config(['filesystems.disks.s3.key' => 'k', 'filesystems.disks.s3.secret' => 's', 'filesystems.disks.s3.bucket' => 'b',
            'filesystems.disks.s3.url' => 'https://files.mustafiz.org', 'filesystems.disks.s3.private_documents' => true]);
        [, $profile] = $this->seeker();
        $profile->update(['resume' => 'https://files.mustafiz.org/resumes/1/a.pdf',
            'certificate' => [['name' => 'C', 'file' => 'https://files.mustafiz.org/certificates/1/c.pdf']]]);
        $fresh = $profile->fresh();
        $this->assertStringContainsString('X-Amz-Signature=', $fresh->resume);
        $this->assertStringContainsString('X-Amz-Signature=', $fresh->toArray()['certificate'][0]['file']);
        // A form that sends the signed link back must not store a link that expires.
        $fresh->update(['resume' => $fresh->resume, 'certificate' => $fresh->certificate]);
        $this->assertSame('resumes/1/a.pdf', $fresh->fresh()->getRawOriginal('resume'));
        $this->assertStringNotContainsString('X-Amz', $fresh->fresh()->getRawOriginal('certificate'));
        config(['filesystems.disks.s3.private_documents' => false]);
        $this->assertSame('resumes/1/a.pdf', $fresh->fresh()->resume);
    }

    public function test_failed_resume_upload_leaves_no_application(): void
    {
        [$user] = $this->seeker();
        $job = $this->job();
        config(['filesystems.disks.s3.bucket' => null]);
        Storage::forgetDisk('s3');
        $file = \Illuminate\Http\UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf');
        $send = fn () => $this->as($user)->post('/api/user/apply/jobs', ['post_job_id' => $job->id, 'resume' => $file], ['Accept' => 'application/json']);
        $send()->assertStatus(503)->assertJsonPath('message', 'The file could not be saved right now. Please try again later.');
        $this->assertSame(0, AppliedJob::count());
        Storage::fake('s3');
        $send()->assertStatus(200);
        $this->assertNotEmpty(AppliedJob::first()->resume);
    }

    public function test_every_listed_application_can_be_opened_and_waiting_entries_are_separate(): void
    {
        $admin = $this->makeAdmin();
        [$user, $profile] = $this->seeker();
        $ids = [];
        foreach (['hiring_request_apply', 'regular_job_apply', 'waiting_list'] as $type) {
            $ids[$type] = AppliedJob::create(['name' => 'A', 'email' => $user->email, 'job_seeker_id' => $profile->id, 'job_type' => $type, 'status' => 'pending'])->id;
        }
        $list = $this->as($admin)->getJson('/api/admin/job-seeker/job/application/list')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('waiting_list', $list);
        foreach (['hiring_request_apply', 'regular_job_apply'] as $type) {
            $this->assertStringContainsString($type, $list);
            $this->as($admin)->getJson("/api/admin/job-seeker/job/application/{$ids[$type]}/details")->assertStatus(200);
        }
        $this->as($admin)->getJson("/api/admin/job-seeker/job/application/{$ids['waiting_list']}/details")->assertStatus(404);
    }

    public function test_wrong_input_types_are_rejected_without_server_error(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/admin/allowed-origins', ['origin_url' => ['x']])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/post-jobs', ['title' => ['x'], 'description' => ['x'], 'category' => ['x']])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/package-addons', ['addon_name' => 'A', 'price' => str_repeat('9', 400)])->assertStatus(422);
        $this->postJson('/api/auth/user/verify-otp', ['otp' => ['1'], 'email' => ['x']])->assertStatus(422);
    }

    public function test_waiting_list_entry_keeps_the_phone_number(): void
    {
        [$user, $profile] = $this->seeker();
        $profile->forceFill(['phone_number' => '2025550123'])->save();
        $cat = $this->category(['name' => 'Kitchen']);
        $this->as($user)->postJson('/api/user/join-waiting-list', ['area' => ['Texas'], 'job_category_id' => $cat->id])->assertSuccessful();
        $this->assertSame('2025550123', AppliedJob::first()->phone);
    }

    public function test_admin_token_check_does_not_need_a_user_with_the_same_id(): void
    {
        $admin = $this->makeAdmin();
        $admin->forceFill(['id' => 5000])->save();
        $this->as($admin)->getJson('/api/auth/admin/check-token')->assertStatus(200);
    }

    public function test_package_without_features_can_be_opened(): void
    {
        $admin = $this->makeAdmin();
        $id = DB::table('packages')->insertGetId(['name' => 'Plain', 'description' => 'x', 'features' => '""', 'price' => 10, 'duration_days' => 30, 'created_at' => now(), 'updated_at' => now()]);
        $this->as($admin)->getJson("/api/admin/packages/{$id}")->assertStatus(200);
    }
}
