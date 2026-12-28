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
        putenv('FRONTEND_URL=https://dev-board-frontend.vercel.app/');
        putenv('CORS_EXTRA_ORIGINS');
        $origins = (require base_path('config/cors.php'))['allowed_origins'];
        $this->assertSame(['https://dev-board-frontend.vercel.app', 'https://devboard.fayajnakib.com'], $origins);

        putenv('FRONTEND_URL=https://devboard.fayajnakib.com,https://dev-board-frontend.vercel.app');
        $origins = (require base_path('config/cors.php'))['allowed_origins'];
        $this->assertSame(['https://devboard.fayajnakib.com', 'https://dev-board-frontend.vercel.app'], $origins);
        putenv('FRONTEND_URL');
    }
}
