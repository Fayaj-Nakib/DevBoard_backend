<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuthMail;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Password recovery with Laravel's password broker: tokens are random, stored hashed,
 * expire after 60 minutes and are deleted when used (single use).
 *
 * No account enumeration: the request endpoint answers the same way, in the same time,
 * for known and unknown addresses (the lookup and the email happen after the response),
 * and the reset endpoint gives one error for every kind of bad link.
 */
class PasswordResetController extends Controller
{
    public const SENT_MESSAGE = 'If an account exists for that address, we have sent a password reset link. It expires in 60 minutes.';

    public const INVALID_MESSAGE = 'This reset link is invalid or has expired. Request a new one.';

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = trim($data['email']);

        defer(function () use ($email) {
            if (! AuthMail::canSend()) {
                return;
            }
            try {
                // The broker also refuses a second link for the same account within 60 s.
                Password::sendResetLink(['email' => $email]);
            } catch (\Throwable $e) {
                Log::warning('Password reset email failed', ['error' => $e::class.': '.$e->getMessage()]);
            }
        });

        return response()->json(['message' => self::SENT_MESSAGE]);
    }

    public function reset(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ]);
                // Opening the link proved control of the inbox.
                if (! $user->hasVerifiedEmail()) {
                    $user->email_verified_at = now();
                }
                $user->save();

                // Sign out everywhere: a reset usually means the old password is not trusted.
                $user->tokens()->delete();
                event(new PasswordReset($user));

                try {
                    $user->sendPasswordChangedNotification();
                } catch (\Throwable $e) {
                    Log::warning('Password changed email failed', ['user_id' => $user->id, 'error' => $e::class.': '.$e->getMessage()]);
                }
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => self::INVALID_MESSAGE, 'errors' => ['token' => [self::INVALID_MESSAGE]]], 422);
        }

        // Two-factor sign-in still applies at the next login.
        return response()->json(['message' => 'Your password has been reset. Sign in with your new password.']);
    }
}
