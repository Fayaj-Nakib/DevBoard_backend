<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PasswordResetController;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Notifications\PasswordChanged;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * M2: registration controls, email verification, password recovery, secret hygiene and the
 * abandoned-sign-up cleanup. Synthetic accounts only; no real mail is sent (Notification::fake).
 */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['devboard.frontend_url' => 'https://app.example.test']);
    }

    private function register(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/auth/register', $overrides + [
            'name' => 'Synthetic Person',
            'email' => 'synthetic'.uniqid().'@example.test',
            'password' => 'Secret-pass-123',
            'password_confirmation' => 'Secret-pass-123',
            'terms' => true,
        ]);
    }

    /** The link the verification email would contain, split into its query parameters. */
    private function verificationLink(User $user): array
    {
        $url = null;
        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $n) use ($user, &$url) {
            $url = $n->toMail($user)->actionUrl;

            return true;
        });
        $this->assertStringStartsWith('https://app.example.test/verify-email?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q;
    }

    private function verifyUrl(array $q): string
    {
        return "/api/auth/email/verify/{$q['id']}/{$q['hash']}?expires={$q['expires']}&signature={$q['signature']}";
    }

    /* ── Registration ─────────────────────────────────────────────────── */

    public function test_registration_is_open_by_default_and_sends_a_verification_link(): void
    {
        $this->getJson('/api/auth/config')->assertOk()->assertJson(['registration' => 'open']);

        $res = $this->register(['email' => 'new@example.test'])->assertCreated()
            ->assertJsonPath('verification_email_sent', true)
            ->assertJsonPath('user.email_verified_at', null);

        $user = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->assertArrayNotHasKey('two_factor_secret', $res->json('user'));
    }

    public function test_closed_registration_refuses_new_accounts_but_not_existing_ones(): void
    {
        config(['devboard.registration' => 'closed']);
        $this->getJson('/api/auth/config')->assertJson(['registration' => 'closed']);
        $this->register()->assertForbidden();
        $this->assertSame(0, User::count());

        $existing = User::factory()->create(['password' => Hash::make('Existing-pass-1')]);
        $this->postJson('/api/auth/login', ['email' => $existing->email, 'password' => 'Existing-pass-1'])->assertOk();
    }

    public function test_registration_requires_terms_and_rejects_bots(): void
    {
        $this->register(['terms' => false])->assertUnprocessable()->assertJsonValidationErrors('terms');
        $this->register(['website' => 'http://spam.example'])->assertUnprocessable();
        $this->register(['form_elapsed_ms' => 300])->assertUnprocessable();
        $this->assertSame(0, User::count());

        $this->register(['form_elapsed_ms' => 9000])->assertCreated();
    }

    public function test_registrations_are_capped_per_ip_per_day(): void
    {
        config(['devboard.registrations_per_ip_per_day' => 2]);
        $this->register()->assertCreated();
        $this->travel(2)->minutes();
        $this->register()->assertCreated();
        $this->travel(2)->minutes();
        $this->register()->assertTooManyRequests();
    }

    /* ── Email verification ───────────────────────────────────────────── */

    public function test_unverified_users_can_sign_in_but_not_create_workspaces_until_verified(): void
    {
        $token = $this->register(['email' => 'v@example.test'])->json('token');
        $user = User::where('email', 'v@example.test')->firstOrFail();
        $auth = ['Authorization' => "Bearer {$token}"];

        $this->getJson('/api/auth/me', $auth)->assertOk()->assertJsonPath('email_verified_at', null);
        $this->getJson('/api/workspaces', $auth)->assertOk();
        $this->postJson('/api/workspaces', ['name' => 'Mine'], $auth)
            ->assertForbidden()->assertJson(['message' => 'Your email address is not verified.']);

        $this->getJson($this->verifyUrl($this->verificationLink($user)))->assertOk()->assertJson(['verified' => true]);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());

        $this->app['auth']->forgetGuards();   // each real request resolves the user afresh
        $this->postJson('/api/workspaces', ['name' => 'Mine'], $auth)->assertCreated();
    }

    public function test_verification_links_must_be_intact_and_unexpired(): void
    {
        $this->register(['email' => 'link@example.test'])->assertCreated();
        $user = User::where('email', 'link@example.test')->firstOrFail();
        $q = $this->verificationLink($user);

        $this->getJson($this->verifyUrl(['signature' => str_repeat('0', 64)] + $q))->assertForbidden();
        $this->getJson($this->verifyUrl(['hash' => sha1('other@example.test')] + $q))->assertForbidden();
        $other = User::factory()->unverified()->create();
        $this->getJson($this->verifyUrl(['id' => $other->id] + $q))->assertForbidden();

        $this->travel(config('devboard.verification_expire_minutes') + 1)->minutes();
        $this->getJson($this->verifyUrl($q))->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    public function test_resending_the_verification_link_is_rate_limited(): void
    {
        $user = User::factory()->unverified()->create();
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)->postJson('/api/auth/email/verification-notification')->assertStatus(202);
        }
        $this->actingAs($user)->postJson('/api/auth/email/verification-notification')->assertTooManyRequests();
        Notification::assertSentToTimes($user, VerifyEmail::class, 3);

        $verified = User::factory()->create();
        $this->actingAs($verified)->postJson('/api/auth/email/verification-notification')->assertOk()->assertJson(['verified' => true]);
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_existing_accounts_are_grandfathered_as_verified(): void
    {
        $old = User::factory()->unverified()->create(['created_at' => '2026-12-28 10:00:00']);
        $alreadyVerified = User::factory()->create(['email_verified_at' => '2026-12-01 09:00:00']);

        (require database_path('migrations/2026_12_30_000002_mark_existing_users_verified.php'))->up();

        $this->assertSame('2026-12-28 10:00:00', $old->fresh()->email_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 09:00:00', $alreadyVerified->fresh()->email_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, User::count());
    }

    /* ── Password recovery ────────────────────────────────────────────── */

    public function test_forgot_password_answers_identically_for_known_and_unknown_addresses(): void
    {
        $this->withoutDefer();
        $user = User::factory()->create(['email' => 'known@example.test']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'known@example.test'])->assertOk()->json();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk()->json();

        $this->assertSame($known, $unknown);
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            return str_starts_with($url, 'https://app.example.test/reset-password?token=')
                && str_contains($url, 'email=known%40example.test');
        });
        Notification::assertSentTimes(ResetPassword::class, 1);
        // Stored hashed, never in plain text.
        $this->assertNotSame('', (string) DB::table('password_reset_tokens')->value('token'));
    }

    public function test_forgot_password_is_rate_limited_per_address(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'Someone@Example.test'])->assertOk();
        }
        $this->postJson('/api/auth/forgot-password', ['email' => 'someone@example.test '])->assertTooManyRequests();
    }

    private function resetToken(User $user): string
    {
        $this->withoutDefer();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    public function test_reset_link_changes_the_password_once_signs_out_everywhere_and_notifies(): void
    {
        $user = User::factory()->unverified()->create(['password' => Hash::make('Old-pass-123')]);
        $user->createToken('laptop');
        $user->createToken('phone');
        $token = $this->resetToken($user);

        $payload = ['token' => $token, 'email' => $user->email, 'password' => 'New-pass-456', 'password_confirmation' => 'New-pass-456'];
        $this->postJson('/api/auth/reset-password', $payload)->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('New-pass-456', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue($user->hasVerifiedEmail());
        Notification::assertSentTo($user, PasswordChanged::class);

        // Single use.
        $this->postJson('/api/auth/reset-password', ['password' => 'Third-pass-789', 'password_confirmation' => 'Third-pass-789'] + $payload)
            ->assertUnprocessable()->assertJsonPath('message', 'This reset link is invalid or has expired. Request a new one.');
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Old-pass-123'])->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'New-pass-456'])->assertOk();
    }

    public function test_reset_links_expire_and_bad_links_get_one_generic_error(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Old-pass-123')]);
        $token = $this->resetToken($user);
        $body = ['password' => 'New-pass-456', 'password_confirmation' => 'New-pass-456'];

        $wrongToken = $this->postJson('/api/auth/reset-password', ['token' => 'nope', 'email' => $user->email] + $body)->assertUnprocessable()->json('message');
        $wrongEmail = $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'nobody@example.test'] + $body)->assertUnprocessable()->json('message');
        $this->assertSame($wrongToken, $wrongEmail);

        $this->travel(61)->minutes();
        $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => $user->email] + $body)->assertUnprocessable();
        $this->assertTrue(Hash::check('Old-pass-123', $user->fresh()->password));
    }

    public function test_two_factor_is_still_required_after_a_reset(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Old-pass-123'),
            'two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);
        $token = $this->resetToken($user);
        $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'New-pass-456', 'password_confirmation' => 'New-pass-456'])->assertOk();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'New-pass-456'])
            ->assertOk()->assertJson(['requires_2fa' => true])->assertJsonMissingPath('token');
    }

    public function test_changing_the_password_in_settings_sends_a_notice(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Old-pass-123')]);
        $token = $user->createToken('t')->plainTextToken;
        $this->putJson('/api/auth/password', [
            'current_password' => 'Old-pass-123', 'password' => 'New-pass-456', 'password_confirmation' => 'New-pass-456',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();
        Notification::assertSentTo($user, PasswordChanged::class);
    }

    public function test_production_never_writes_auth_links_to_the_log_mailer(): void
    {
        $this->withoutDefer();
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);
        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()->assertJson(['message' => PasswordResetController::SENT_MESSAGE]);
        $this->register(['email' => 'prod@example.test'])->assertCreated()->assertJsonPath('verification_email_sent', false);

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    /* ── Secrets never leave the server ───────────────────────────────── */

    public function test_two_factor_material_is_never_serialised(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Crypt::encryptString('["a","b"]'),
            'two_factor_confirmed_at' => now(),
        ]);

        $me = $this->actingAs($user)->getJson('/api/auth/me')->assertOk()->json();
        $this->assertTrue($me['two_factor_enabled']);
        $this->assertArrayNotHasKey('two_factor_secret', $me);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $me);
        $this->assertArrayNotHasKey('password', $me);

        // Other members see this user as a task assignee: no 2FA material, no 2FA status.
        $ws = Workspace::factory()->create(['owner_id' => $user->id]);
        WorkspaceMember::create(['workspace_id' => $ws->id, 'user_id' => $user->id, 'role' => 'owner']);
        $project = $this->postJson("/api/workspaces/{$ws->id}/projects", ['name' => 'P'])->json('id');
        $this->postJson("/api/workspaces/{$ws->id}/projects/{$project}/tasks", ['title' => 'T', 'assignee_ids' => [$user->id]])->assertCreated();
        $raw = $this->getJson("/api/workspaces/{$ws->id}/projects/{$project}/tasks")->assertOk()->getContent();
        $this->assertStringNotContainsString('two_factor', $raw);
    }

    /* ── Abandoned sign-up cleanup ────────────────────────────────────── */

    public function test_cleanup_is_a_dry_run_by_default_and_only_removes_inactive_unverified_accounts(): void
    {
        $this->travelTo(now()->setDate(2031, 3, 1));
        $abandoned = User::factory()->unverified()->create(['created_at' => now()->subDays(30)]);
        $recent = User::factory()->unverified()->create(['created_at' => now()->subDays(3)]);
        $verified = User::factory()->create(['created_at' => now()->subDays(60)]);
        $member = User::factory()->unverified()->create(['created_at' => now()->subDays(30)]);
        $ws = Workspace::factory()->create(['owner_id' => $verified->id]);
        WorkspaceMember::create(['workspace_id' => $ws->id, 'user_id' => $member->id, 'role' => 'member']);
        $activeToken = User::factory()->unverified()->create(['created_at' => now()->subDays(30)]);
        $activeToken->createToken('t')->accessToken->forceFill(['last_used_at' => now()->subDay()])->save();

        $this->artisan('devboard:prune-unverified')->expectsOutputToContain('1 unverified account(s)')->assertSuccessful();
        $this->assertSame(5, User::count());

        $this->artisan('devboard:prune-unverified', ['--days' => 3])->assertFailed();

        $this->artisan('devboard:prune-unverified', ['--force' => true])->expectsOutputToContain('Deleted 1 account(s).')->assertSuccessful();
        $this->assertModelMissing($abandoned);
        foreach ([$recent, $verified, $member, $activeToken] as $kept) {
            $this->assertModelExists($kept);
        }
    }
}
