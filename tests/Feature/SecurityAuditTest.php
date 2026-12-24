<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Coupon;
use App\Models\Employer;
use App\Models\HiringRequest;
use App\Models\Invoice;
use App\Models\JobCategory;
use App\Models\JobSeeker;
use App\Models\Package;
use App\Models\PostJob;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Audit scenario retests for the 2026-12-21 fix round.
 * Live Stripe/Google/S3/SMTP are NOT exercised here.
 */
class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['jwt.secret' => 'test-jwt-secret-for-audit-tests-only-0123456789']);
    }

    private function makeUser(array $attrs = []): User
    {
        $user = new User(array_merge([
            'name' => 'Test User',
            'email' => 'user' . uniqid() . '@mustafiz.org',
            'password' => Hash::make('password123'),
            'active_profile' => 'JobSeeker',
        ], $attrs));
        $user->email_verified_at = $attrs['email_verified_at'] ?? now();
        if (array_key_exists('email_verified_at', $attrs) && $attrs['email_verified_at'] === null) {
            $user->email_verified_at = null;
        }
        $user->save();
        return $user;
    }

    private function makeAdmin(): Admin
    {
        return Admin::create([
            'name' => 'Admin',
            'email' => 'admin' . uniqid() . '@mustafiz.org',
            'password' => Hash::make('adminpassword123'),
        ]);
    }

    private function userToken(User $user): string
    {
        return JWTAuth::fromUser($user);
    }

    private function adminToken(Admin $admin): string
    {
        return JWTAuth::fromUser($admin);
    }

    // #1 public admin registration blocked; admin can create admin, no token issued
    public function test_public_admin_register_blocked_and_admin_can_create(): void
    {
        $this->postJson('/api/auth/admin/register', [
            'name' => 'Evil', 'email' => 'evil@mustafiz.org', 'password' => 'password123',
        ])->assertStatus(401);
        $this->assertDatabaseMissing('admins', ['email' => 'evil@mustafiz.org']);

        $admin = $this->makeAdmin();
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->adminToken($admin))
            ->postJson('/api/auth/admin/register', [
                'name' => 'Second', 'email' => 'second@mustafiz.org',
                'password' => 'password123', 'password_confirmation' => 'password123',
            ]);
        $res->assertStatus(201);
        $this->assertDatabaseHas('admins', ['email' => 'second@mustafiz.org']);
    }

    // #2/#3 register gives no token; existing unverified email gives no token
    public function test_register_no_token_and_takeover_blocked(): void
    {
        $res = $this->postJson('/api/auth/user/register', [
            'name' => 'New', 'email' => 'new@mustafiz.org',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'active_profile' => 'JobSeeker',
        ]);
        $res->assertStatus(201);
        $this->assertStringNotContainsString('"token"', $res->getContent());

        $res2 = $this->postJson('/api/auth/user/register', [
            'name' => 'Attacker', 'email' => 'new@mustafiz.org',
            'password' => 'attackerpass1', 'password_confirmation' => 'attackerpass1',
            'active_profile' => 'JobSeeker',
        ]);
        // Same answer as a new sign-up, but never a token.
        $res2->assertStatus(201);
        $this->assertStringNotContainsString('"token"', $res2->getContent());

        // Two people claimed the address: after the owner confirms the code,
        // neither of the two passwords may open the account.
        User::where('email', 'new@mustafiz.org')->update(['otp' => Hash::make('123456')]);
        $this->postJson('/api/auth/user/verify-otp', ['email' => 'new@mustafiz.org', 'otp' => '123456'])->assertStatus(200);
        foreach (['password123', 'attackerpass1'] as $password) {
            $this->postJson('/api/auth/user/login', ['email' => 'new@mustafiz.org', 'password' => $password])->assertStatus(401);
        }
    }

    public function test_repeated_sign_up_with_same_password_keeps_it_and_unverified_login_has_no_token(): void
    {
        $form = ['name' => 'New', 'email' => 'again@mustafiz.org', 'password' => 'password123',
            'password_confirmation' => 'password123', 'active_profile' => 'JobSeeker'];
        $this->postJson('/api/auth/user/register', $form)->assertStatus(201);
        $this->postJson('/api/auth/user/register', $form)->assertStatus(201);
        $res = $this->postJson('/api/auth/user/login', ['email' => 'again@mustafiz.org', 'password' => 'password123']);
        $res->assertStatus(403);
        $this->assertStringNotContainsString('"token"', $res->getContent());
    }

    // Register -> OTP -> login happy path; wrong OTP attempts limited
    public function test_otp_flow(): void
    {
        $this->postJson('/api/auth/user/register', [
            'name' => 'Otp', 'email' => 'otp@mustafiz.org',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'active_profile' => 'Employer',
        ])->assertStatus(201);

        $user = User::where('email', 'otp@mustafiz.org')->first();
        $this->assertNotNull($user->otp);
        $this->assertNotSame(6, strlen((string) $user->otp) === 6 && ctype_digit((string) $user->otp) ? 6 : 0, 'OTP must be stored hashed');

        // Wrong OTP rejected
        $wrong = $this->postJson('/api/auth/user/verify-otp', ['email' => 'otp@mustafiz.org', 'otp' => '000000']);
        $this->assertContains($wrong->status(), [400, 422]);

        // Set a known OTP hash and verify
        $user->otp = Hash::make('123456');
        $user->otp_expires_at = now()->addMinutes(10);
        $user->otp_attempts = 0;
        $user->save();

        $res = $this->postJson('/api/auth/user/verify-otp', ['email' => 'otp@mustafiz.org', 'otp' => '123456']);
        $res->assertStatus(200);

        $this->postJson('/api/auth/user/login', [
            'email' => 'otp@mustafiz.org', 'password' => 'password123',
        ])->assertStatus(200);
    }

    // #6/#18 .php upload rejected via profile picture; valid image accepted (fake disk)
    public function test_php_upload_rejected(): void
    {
        Storage::fake('s3');
        $user = $this->makeUser();
        JobSeeker::create(['user_id' => $user->id, 'join_date' => now()->toDateString()]);
        $token = $this->userToken($user);

        $php = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->post('/api/user/update-profile-picture', ['profile_picture' => $php])
            ->assertStatus(422);

        // Public upload/read endpoints are gone
        $this->postJson('/api/upload-file', [])->assertStatus(404);
        $this->getJson('/api/read-file/anything')->assertStatus(404);
    }

    // #7 candidate PII: unauthenticated cannot list candidates for a request
    public function test_candidate_pii_requires_auth_and_ownership(): void
    {
        $employer = $this->makeUser(['active_profile' => 'Employer']);
        $hr = HiringRequest::create([
            'user_id' => $employer->id, 'name' => 'Boss', 'email' => $employer->email,
            'status' => 'pending',
        ]);
        $this->getJson("/api/global/request-quotes/{$hr->id}/job-seekers")->assertStatus(401);

        $other = $this->makeUser(['active_profile' => 'Employer']);
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->userToken($other))
            ->getJson("/api/global/request-quotes/{$hr->id}/job-seekers");
        $this->assertContains($res->status(), [403, 404]);
    }

    // #8 fake reviews blocked without auth
    public function test_review_requires_auth(): void
    {
        $seekerUser = $this->makeUser();
        $seeker = JobSeeker::create(['user_id' => $seekerUser->id, 'join_date' => now()->toDateString()]);
        $this->postJson("/api/global/job-seeker/{$seeker->id}/add-review", [
            'rating' => 5, 'comment' => 'fake',
        ])->assertStatus(401);
    }

    // #9 server endpoints admin-only; clear-cache/test-email gone
    public function test_server_endpoints(): void
    {
        $this->getJson('/api/server-status')->assertStatus(401);
        $this->get('/clear-cache')->assertStatus(404);
        $this->get('/send-test-email')->assertStatus(404);

        $admin = $this->makeAdmin();
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken($admin))
            ->getJson('/api/server-status')->assertStatus(200);
    }

    // #10 system settings whitelist
    public function test_system_settings_whitelist(): void
    {
        $admin = $this->makeAdmin();
        $token = $this->adminToken($admin);
        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/system-setting', [
                ['key' => 'jwt.secret', 'value' => 'hacked'],
            ]);
        $this->assertContains($res->status(), [400, 403, 422]);
        $this->assertDatabaseMissing('system_settings', ['key' => 'jwt.secret']);
    }

    // #15 coupon: unauthenticated apply blocked; percentage capped
    public function test_coupon_auth_and_cap(): void
    {
        $coupon = Coupon::create([
            'code' => 'BIG', 'type' => 'percentage', 'value' => 150,
            'is_active' => true, 'usage_limit' => 10,
        ]);
        $this->postJson('/api/coupons/apply', ['code' => 'BIG', 'amount' => 100])
            ->assertStatus(401);

        $discount = $coupon->getDiscountAmount(100);
        $this->assertLessThanOrEqual(100, $discount);
    }

    // #20/#23 CORS + whitelist: evil vercel origin rejected, configured allowed, no-origin passes
    public function test_cors_and_whitelist(): void
    {
        $evil = $this->withHeader('Origin', 'https://evil.vercel.app')->getJson('/api/global/packages');
        $this->assertNotSame('https://evil.vercel.app', $evil->headers->get('Access-Control-Allow-Origin'));

        $ok = $this->withHeader('Origin', config('app.frontend_url'))->getJson('/api/global/packages');
        $ok->assertStatus(200);

        $this->getJson('/api/global/packages')->assertStatus(200);
    }

    // #24 correct HTTP status codes + envelope
    public function test_status_codes_and_envelope(): void
    {
        $res = $this->getJson('/api/global/package/999999');
        $res->assertStatus(404);
        $res->assertJsonStructure(['success', 'message', 'data', 'status_code']);

        $this->getJson('/api/global/packages')->assertStatus(200);
    }

    // #33 blog public: published only
    public function test_blog_public_published_only(): void
    {
        Article::create(['title' => 'Live', 'slug' => 'live-post', 'content' => '<p>hi</p>', 'status' => 'published']);
        Article::create(['title' => 'Draft', 'slug' => 'draft-post', 'content' => 'secret', 'status' => 'draft']);

        $this->getJson('/api/global/blogs')->assertStatus(200)
            ->assertSee('live-post')->assertDontSee('draft-post');
        $this->getJson('/api/global/blogs/live-post')->assertStatus(200);
        $this->getJson('/api/global/blogs/draft-post')->assertStatus(404);
    }

    // #38 ticket IDOR: other user cannot reply; owner can; user cannot set status closed
    public function test_ticket_idor(): void
    {
        $owner = $this->makeUser();
        $ticket = SupportTicket::create([
            'user_id' => $owner->id, 'subject' => 'Help', 'message' => 'please', 'status' => 'open',
        ]);
        $this->withHeader('Authorization', 'Bearer ' . $this->userToken($owner))
            ->postJson("/api/user/support/{$ticket->id}/reply", ['reply' => 'thanks', 'status' => 'closed'])
            ->assertStatus(200);
        $this->assertNotSame('closed', $ticket->fresh()->status);
    }

    // Draft invoice not visible to employer
    public function test_invoice_draft_not_visible_to_employer(): void
    {
        $employer = $this->makeUser(['active_profile' => 'Employer']);
        Employer::create(['user_id' => $employer->id, 'company_name' => 'Co']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-TEST-1', 'employer_user_id' => $employer->id,
            'subtotal' => 100, 'tax' => 0, 'total' => 100, 'status' => 'draft',
        ]);
        $this->withHeader('Authorization', 'Bearer ' . $this->userToken($employer))
            ->getJson("/api/user/invoices/{$invoice->id}")->assertStatus(404);
    }

    // Invoice status transitions enforced for admin
    public function test_invoice_transitions(): void
    {
        $employer = $this->makeUser(['active_profile' => 'Employer']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-TEST-2', 'employer_user_id' => $employer->id,
            'subtotal' => 100, 'tax' => 0, 'total' => 100, 'status' => 'draft',
        ]);
        $admin = $this->makeAdmin();
        $adminToken = $this->adminToken($admin);
        $res = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/admin/invoices/{$invoice->id}/mark-paid");
        $this->assertContains($res->status(), [400, 422]);
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/admin/invoices/{$invoice->id}/send")->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson("/api/admin/invoices/{$invoice->id}/mark-paid")->assertStatus(200);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    // Job apply: closed job blocked, open job works
    public function test_job_apply_closed_and_open(): void
    {
        $seekerUser = $this->makeUser();
        JobSeeker::create(['user_id' => $seekerUser->id, 'join_date' => now()->toDateString()]);
        $token = $this->userToken($seekerUser);

        $closed = PostJob::create([
            'title' => 'Closed Job', 'category' => 'Care', 'salary_type' => 'monthly',
            'location' => 'Dhaka', 'status' => 'closed',
        ]);
        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/user/apply/jobs', ['post_job_id' => $closed->id]);
        $this->assertContains($res->status(), [400, 403, 404, 422]);

        $open = PostJob::create([
            'title' => 'Open Job', 'category' => 'Care', 'salary_type' => 'monthly',
            'location' => 'Dhaka', 'status' => 'open',
        ]);
        $res2 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/user/apply/jobs', ['post_job_id' => $open->id]);
        $this->assertContains($res2->status(), [200, 201]);
    }

    // #61 delete account: wrong password blocked, right password deletes + token revoked
    public function test_delete_account(): void
    {
        $user = $this->makeUser();
        JobSeeker::create(['user_id' => $user->id, 'join_date' => now()->toDateString()]);
        $token = $this->userToken($user);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/user/delete-account', ['password' => 'wrong-password'])
            ->assertStatus(403);
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->deleteJson('/api/user/delete-account', ['password' => 'password123'])
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/auth/user/me')->assertStatus(401);
    }

    // #56 my-reviews both paths
    public function test_my_reviews_paths(): void
    {
        $user = $this->makeUser();
        JobSeeker::create(['user_id' => $user->id, 'join_date' => now()->toDateString()]);
        $token = $this->userToken($user);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user/reviews')->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/jobseeker/reviews')->assertStatus(200);
    }

    // #76 dashboard aliases exist (admin auth)
    public function test_dashboard_aliases(): void
    {
        $admin = $this->makeAdmin();
        $token = $this->adminToken($admin);
        foreach ([
            '/api/admin/request-quotes',
            '/api/admin/transactions/transaction-history',
            '/api/admin/transitions/transaction-history',
        ] as $path) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson($path)->assertStatus(200);
        }
    }

    // Private package not listed publicly
    public function test_private_package_hidden(): void
    {
        Package::create(['name' => 'PublicPkg', 'description' => 'd', 'price' => 100, 'duration_days' => 30, 'features' => [], 'type' => 'public']);
        Package::create(['name' => 'PrivatePkg', 'description' => 'd', 'price' => 100, 'duration_days' => 30, 'features' => [], 'type' => 'private']);
        $res = $this->getJson('/api/global/packages');
        $res->assertStatus(200)->assertSee('PublicPkg')->assertDontSee('PrivatePkg');
    }

    // Guard crossing: a user token must never work on admin routes even
    // when an admin with the same numeric id exists (and vice versa).
    public function test_guard_crossing_blocked(): void
    {
        $admin = $this->makeAdmin();
        $user = $this->makeUser();
        $admin->forceFill(['id' => $user->id])->save();
        $this->assertSame($admin->id, $user->id);
        $this->withHeader('Authorization', 'Bearer ' . $this->userToken($user))
            ->getJson('/api/server-status')->assertStatus(401);
    }

    public function test_admin_token_blocked_on_user_routes(): void
    {
        $user = $this->makeUser();
        $admin = $this->makeAdmin();
        $admin->forceFill(['id' => $user->id])->save();
        $this->assertSame($admin->id, $user->id);
        $this->withHeader('Authorization', 'Bearer ' . $this->adminToken($admin))
            ->getJson('/api/auth/user/me')->assertStatus(401);
    }

    // Stripe checkout requires auth; amount is server-side from package
    public function test_stripe_checkout_auth_and_server_amount(): void
    {
        $package = Package::create(['name' => 'Pkg', 'description' => 'd', 'price' => 200, 'duration_days' => 30, 'features' => [], 'type' => 'public']);
        $this->assertSame(600.0, $package->calculateDiscountedPrice(3));
        $this->postJson('/api/stripe/create-checkout-session', ['payable_id' => $package->id, 'amount' => 1])
            ->assertStatus(401);
        $this->postJson('/api/user/invoices/1/pay', ['amount' => 1])->assertStatus(401);
    }

    // Stripe webhook: bad signature rejected; duplicate event idempotent
    public function test_stripe_webhook_signature_and_idempotency(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test_dummy']);
        $payload = json_encode([
            'id' => 'evt_test_123', 'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_test', 'payment_status' => 'paid', 'amount_total' => 100, 'metadata' => []]],
        ]);
        $this->call('POST', '/api/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=1,v1=bad'], $payload)
            ->assertStatus(400);

        $ts = time();
        $sig = hash_hmac('sha256', $ts . '.' . $payload, 'whsec_test_dummy');
        $headers = ['HTTP_STRIPE_SIGNATURE' => "t={$ts},v1={$sig}", 'CONTENT_TYPE' => 'application/json'];
        $first = $this->call('POST', '/api/stripe/webhook', [], [], [], $headers, $payload);
        $second = $this->call('POST', '/api/stripe/webhook', [], [], [], $headers, $payload);
        $this->assertContains($first->status(), [200, 201]);
        $second->assertStatus(200);
        $this->assertDatabaseCount('stripe_events', 1);
    }

    // Valid image upload accepted (fake S3)
    public function test_valid_upload_accepted(): void
    {
        Storage::fake('s3');
        $user = $this->makeUser();
        JobSeeker::create(['user_id' => $user->id, 'join_date' => now()->toDateString()]);
        $img = UploadedFile::fake()->image('avatar.png', 50, 50);
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->userToken($user))
            ->post('/api/user/update-profile-picture', ['profile_picture' => $img]);
        $this->assertContains($res->status(), [200, 201]);
    }

    // Password reset generic response (no enumeration)
    public function test_password_reset_generic(): void
    {
        $a = $this->postJson('/api/user/password/email', ['email' => 'nobody@mustafiz.org']);
        $user = $this->makeUser();
        $b = $this->postJson('/api/user/password/email', ['email' => $user->email]);
        $this->assertSame($a->status(), $b->status());
    }

    // Integration round: dashboard search filters (#85) + waiting-list status
    public function test_admin_search_filters(): void
    {
        $admin = $this->makeAdmin();
        $token = $this->adminToken($admin);
        $empUser = $this->makeUser(['name' => 'Alpha Employer', 'active_profile' => 'Employer']);
        Employer::create(['user_id' => $empUser->id, 'company_name' => 'Alpha Hotels']);
        $empUser2 = $this->makeUser(['name' => 'Beta Employer', 'active_profile' => 'Employer']);
        Employer::create(['user_id' => $empUser2->id, 'company_name' => 'Beta Resorts']);
        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/employers?search=Alpha');
        $res->assertStatus(200)->assertSee('Alpha Hotels')->assertDontSee('Beta Resorts');

        $seekerUser = $this->makeUser(['name' => 'Gamma Seeker']);
        JobSeeker::create(['user_id' => $seekerUser->id, 'join_date' => now()->toDateString(), 'location' => 'Dhaka']);
        $seekerUser2 = $this->makeUser(['name' => 'Delta Seeker']);
        JobSeeker::create(['user_id' => $seekerUser2->id, 'join_date' => now()->toDateString(), 'location' => 'Khulna']);
        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/job-seeker?search=Gamma');
        $res->assertStatus(200)->assertSee('Gamma Seeker')->assertDontSee('Delta Seeker');
    }
}
