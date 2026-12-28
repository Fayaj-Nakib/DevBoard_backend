<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private function tokens(User $user, int $n): array
    {
        return array_map(fn () => $user->createToken('api-token')->plainTextToken, range(1, $n));
    }

    public function test_password_change_revokes_every_other_token(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);
        [$current, $other1, $other2] = $this->tokens($user, 3);

        $this->withToken($current)->putJson('/api/auth/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertOk()->assertJson(['revoked_tokens' => 2]);

        $this->assertTrue(Hash::check('new-password-2', $user->fresh()->password));
        $this->assertSame(1, $user->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($other1)->getJson('/api/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/auth/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web'); // login runs on the web guard in a fresh request
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'old-password-1'])->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'new-password-2'])->assertOk();
    }

    public function test_wrong_current_password_changes_nothing(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);
        [$current, $other] = $this->tokens($user, 2);

        $this->withToken($current)->putJson('/api/auth/password', [
            'current_password' => 'not-it',
            'password' => 'new-password-2',
            'password_confirmation' => 'new-password-2',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->assertTrue(Hash::check('old-password-1', $user->fresh()->password));
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_new_password_is_validated(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);
        [$token] = $this->tokens($user, 1);

        $this->withToken($token)->putJson('/api/auth/password', [
            'current_password' => 'old-password-1',
            'password' => 'old-password-1',
            'password_confirmation' => 'old-password-1',
        ])->assertJsonValidationErrors(['password']);

        $this->withToken($token)->putJson('/api/auth/password', [
            'current_password' => 'old-password-1',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertJsonValidationErrors(['password']);
    }

    public function test_logout_others_keeps_only_the_current_token(): void
    {
        $user = User::factory()->create();
        [$current] = $this->tokens($user, 4);

        $this->withToken($current)->postJson('/api/auth/logout-others')->assertOk()->assertJson(['revoked_tokens' => 3]);
        $this->assertSame(1, $user->tokens()->count());
        $this->getJson('/api/auth/password')->assertStatus(405);
    }

    public function test_password_change_requires_auth(): void
    {
        $this->putJson('/api/auth/password', [])->assertUnauthorized();
        $this->postJson('/api/auth/logout-others')->assertUnauthorized();
    }
}
