<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsOriginsTest extends TestCase
{
    public function test_preflight_allows_frontend_url_and_custom_domain(): void
    {
        foreach (['https://dev-board-frontend.vercel.app', 'https://devboard.fayajnakib.com'] as $origin) {
            config(['cors.allowed_origins' => ['https://dev-board-frontend.vercel.app', 'https://devboard.fayajnakib.com']]);
            $this->call('OPTIONS', '/api/auth/me', [], [], [], [
                'HTTP_ORIGIN' => $origin,
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            ])->assertHeader('Access-Control-Allow-Origin', $origin);
        }
    }

    public function test_config_merges_frontend_url_with_extra_origins(): void
    {
        $saved = [];
        foreach (['FRONTEND_URL', 'CORS_EXTRA_ORIGINS'] as $k) {
            $saved[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
        }
        $set = function (string $k, ?string $v): void {
            if ($v === null) {
                unset($_ENV[$k], $_SERVER[$k]);
                putenv($k);
            } else {
                $_ENV[$k] = $_SERVER[$k] = $v;
                putenv("$k=$v");
            }
        };

        try {
            $set('CORS_EXTRA_ORIGINS', null);
            $set('FRONTEND_URL', 'https://dev-board-frontend.vercel.app/');
            $this->assertSame(
                ['https://dev-board-frontend.vercel.app', 'https://devboard.fayajnakib.com'],
                (require base_path('config/cors.php'))['allowed_origins'],
            );

            $set('FRONTEND_URL', 'https://devboard.fayajnakib.com,https://dev-board-frontend.vercel.app');
            $this->assertSame(
                ['https://devboard.fayajnakib.com', 'https://dev-board-frontend.vercel.app'],
                (require base_path('config/cors.php'))['allowed_origins'],
            );
        } finally {
            foreach ($saved as $k => [$env, $server, $put]) {
                $env === null ? $set($k, null) : $set($k, $env);
                if ($server !== null) {
                    $_SERVER[$k] = $server;
                }
                if ($put === false) {
                    putenv($k);
                }
            }
        }
    }
}
