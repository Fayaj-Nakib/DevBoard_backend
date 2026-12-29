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
    // FRONTEND_URL plus CORS_EXTRA_ORIGINS (both comma-separated). The extra list defaults
    // to the custom domain so it works without changing the hosting environment.
    'allowed_origins' => array_values(array_unique(array_filter(
        array_map(
            fn (string $o) => rtrim(trim($o), '/'),
            explode(',', env('FRONTEND_URL', 'http://localhost:3000').','.env('CORS_EXTRA_ORIGINS', 'https://devboard.fayajnakib.com'))
        )
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 86400,

    'supports_credentials' => false,

];
