<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuthMail;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EmailVerificationController extends Controller
{
    /**
     * Follow a verification link. The frontend passes on id, hash, expires and signature
     * from the email; the signature (relative, time-limited) is the proof. No session is
     * needed, so the link works on any device.
     */
    public function verify(Request $request, string $id, string $hash): JsonResponse
    {
        $invalid = fn () => response()->json(['message' => 'This verification link is invalid or has expired.'], 403);

        if (! $request->hasValidRelativeSignature()) {
            return $invalid();
        }

        $user = User::find($id);
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $invalid();
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return response()->json(['message' => 'Email verified.', 'verified' => true]);
    }

    /** Send a new verification link to the signed-in user. */
    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already verified.', 'verified' => true]);
        }

        $sent = self::sendLink($user);

        return response()->json(
            ['message' => $sent ? 'Verification email sent.' : 'We could not send the email right now. Try again in a few minutes.', 'sent' => $sent],
            $sent ? 202 : 503,
        );
    }

    /** Send the link; a mail failure is logged (without the link) and reported, never thrown. */
    public static function sendLink(User $user): bool
    {
        if (! AuthMail::canSend()) {
            return false;
        }

        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Verification email failed', ['user_id' => $user->id, 'error' => $e::class.': '.$e->getMessage()]);

            return false;
        }
    }
}
