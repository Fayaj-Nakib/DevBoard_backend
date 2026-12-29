<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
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
            'attachment', 'automationRule', 'comment', 'dependency', 'field', 'importJob', 'label',
            'milestone', 'notification', 'project', 'sprint', 'status', 'task', 'template', 'timeLog',
            'user', 'webhook', 'workspace',
        ], $uuid));

        // Credential endpoints: per email+IP (slows targeted guessing) and per IP (slows spraying).
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // Authenticated API: generous per-user ceiling against runaway clients/scripts.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));
    }
}
