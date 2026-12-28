<?php

return [

    /*
     * Which routes CORS headers are applied to.
     * 'api/*' covers every endpoint in routes/api.php.
     */
    'paths' => ['*'],

    'allowed_methods' => ['*'],

    /*
     * Set FRONTEND_URL to the exact frontend origin(s), comma-separated, e.g.
     * https://devboard.fayajnakib.com,https://dev-board-frontend.vercel.app
     * (keep the old origin listed while users move to a new domain).
     */
    'allowed_origins' => array_filter(
        array_map(
            fn (string $o) => rtrim(trim($o), '/'),
            explode(',', env('FRONTEND_URL', 'http://localhost:3000'))
        )
    ),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 86400,

    'supports_credentials' => false,

];
