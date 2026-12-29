<?php

namespace App\Providers;

use App\Mail\Transport\BrevoTransport;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every routed model has a UUID key: a malformed id in the URL is a 404 at routing,
        // before it reaches Postgres (which would reject it with a 500).
        $uuid = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
        Route::patterns(array_fill_keys([
            'attachment', 'automationRule', 'comment', 'dependency', 'field', 'importBatch', 'importJob', 'label',
            'milestone', 'notification', 'project', 'record', 'recordField', 'recordLink', 'recordType', 'savedView',
            'sprint', 'status', 'task', 'template', 'timeLog', 'user', 'webhook', 'workspace',
        ], $uuid));

        // Credential endpoints: per email+IP (slows targeted guessing) and per IP (slows spraying).
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // Sign-up: a daily cap per IP on top of the per-minute "auth" limit.
        RateLimiter::for('register', fn (Request $request) => Limit::perDay(config('devboard.registrations_per_ip_per_day'))->by('register|'.$request->ip()));

        // Password recovery: per address (no inbox flooding) and per IP (no address sweeping).
        // Limits key on what was submitted, never on whether the account exists.
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perHour(3)->by('reset-email|'.hash('sha256', strtolower(trim((string) $request->input('email'))))),
            Limit::perHour(10)->by('reset-ip|'.$request->ip()),
        ]);

        // Verification: resend is per user; following a link is per IP.
        RateLimiter::for('verification', fn (Request $request) => $request->user()
            ? [Limit::perMinutes(10, 3)->by('verify-user|'.$request->user()->id), Limit::perDay(10)->by('verify-user-day|'.$request->user()->id)]
            : Limit::perMinute(10)->by('verify-ip|'.$request->ip()));

        // Authenticated API: generous per-user ceiling against runaway clients/scripts.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));

        // Tracker imports parse up to 5,000 rows in memory: per user, per hour.
        RateLimiter::for('import-preview', fn (Request $request) => Limit::perHour(20)->by('import-preview|'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('import-apply', fn (Request $request) => Limit::perHour(10)->by('import-apply|'.($request->user()?->id ?: $request->ip())));

        // Mail over Brevo's HTTPS API (MAIL_MAILER=brevo).
        Mail::extend('brevo', fn (array $config) => new BrevoTransport(
            $this->app->make(HttpFactory::class),
            (string) ($config['key'] ?? ''),
            (string) ($config['endpoint'] ?? 'https://api.brevo.com/v3/smtp/email'),
            (int) ($config['timeout'] ?? 10),
        ));

        // Links in auth emails open the frontend, which calls the API.
        VerifyEmail::createUrlUsing(function (User $user) {
            // Relative signature: the API sits behind a TLS-terminating proxy, so the
            // scheme/host the app sees can differ from the public one.
            $signed = URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes(config('devboard.verification_expire_minutes')),
                ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
                absolute: false,
            );
            parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

            return config('devboard.frontend_url').'/verify-email?'.http_build_query([
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
                'expires' => $query['expires'] ?? '',
                'signature' => $query['signature'] ?? '',
            ]);
        });

        ResetPassword::createUrlUsing(fn (User $user, string $token) => config('devboard.frontend_url').'/reset-password?'.http_build_query([
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]));
    }
}
