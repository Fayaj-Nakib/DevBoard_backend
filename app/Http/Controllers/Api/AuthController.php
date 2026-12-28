<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    /** Public settings the sign-in pages need. */
    public function config(): JsonResponse
    {
        return response()->json(['registration' => config('devboard.registration')]);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        if (config('devboard.registration') !== 'open') {
            return response()->json(['message' => 'Registration is currently closed.'], 403);
        }

        // A form completed faster than a person can type is a script.
        if ($request->filled('form_elapsed_ms') && (int) $request->form_elapsed_ms < 1500) {
            return response()->json(['message' => 'Registration failed. Please try again.'], 422);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => trim($request->email),
            'password' => Hash::make($request->password),
        ]);

        // The account works at once; creating workspaces and importing wait for verification.
        $sent = EmailVerificationController::sendLink($user);
        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'user' => $user->fresh()->append('two_factor_enabled'),
            'token' => $token,
            'verification_email_sent' => $sent,
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        if (! Auth::attempt($request->only('email', 'password'))) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        /** @var User $user */
        $user = Auth::user();

        // If 2FA is enabled, prompt for TOTP before issuing a token
        if ($user->two_factor_confirmed_at && $user->two_factor_secret) {
            Auth::logout();

            return response()->json(['requires_2fa' => true], 200);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json(['user' => $user, 'token' => $token]);
    }

    public function twoFactorChallenge(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'code' => 'required|string',
        ]);

        if (! Auth::attempt($request->only('email', 'password'))) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! $user->two_factor_confirmed_at || ! $user->two_factor_secret) {
            // 2FA not set up — just issue the token
            $token = $user->createToken('api-token')->plainTextToken;

            return response()->json(['user' => $user, 'token' => $token]);
        }

        $secret = Crypt::decryptString($user->two_factor_secret);
        $g2fa = new Google2FA;
        $valid = $g2fa->verifyKey($secret, $request->code);

        if (! $valid) {
            Auth::logout();

            return response()->json(['message' => 'Invalid 2FA code.'], 422);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json(['user' => $user, 'token' => $token]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->append('two_factor_enabled'));
    }

    /**
     * Change the password. Every other token for this user is revoked, so any
     * session or script that used the old credentials stops working at once.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['password' => Hash::make($request->password)])->save();
        $revoked = $this->revokeOtherTokens($request);

        try {
            $user->sendPasswordChangedNotification();
        } catch (\Throwable $e) {
            Log::warning('Password changed email failed', ['user_id' => $user->id, 'error' => $e::class.': '.$e->getMessage()]);
        }

        return response()->json(['message' => 'Password updated.', 'revoked_tokens' => $revoked]);
    }

    /** Sign out every other session/device (all tokens except the one making this request). */
    public function logoutOthers(Request $request): JsonResponse
    {
        return response()->json(['revoked_tokens' => $this->revokeOtherTokens($request)]);
    }

    private function revokeOtherTokens(Request $request): int
    {
        $current = $request->user()->currentAccessToken();

        return $request->user()->tokens()
            ->when($current && $current->getKey(), fn ($q) => $q->whereKeyNot($current->getKey()))
            ->delete();
    }

    public function updateMe(Request $request): JsonResponse
    {
        $request->validate([
            'digest_enabled' => 'sometimes|boolean',
            'digest_hour' => 'sometimes|integer|min:0|max:23',
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->update($request->only('digest_enabled', 'digest_hour'));

        return response()->json($user->fresh());
    }
}
