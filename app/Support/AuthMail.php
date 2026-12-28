<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Guard for emails that carry sign-in secrets (verification and reset links).
 *
 * The "log" and "array" mailers write the whole message, link included, to the log. That
 * is fine on a developer machine but would put live tokens into production logs, so in
 * production those mailers are refused for auth mail and a warning (without the link)
 * is logged instead.
 */
final class AuthMail
{
    public static function canSend(): bool
    {
        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            Log::warning('Auth email not sent: MAIL_MAILER is "'.config('mail.default').'" in production. Configure MAIL_MAILER=brevo and BREVO_API_KEY.');

            return false;
        }

        return true;
    }
}
