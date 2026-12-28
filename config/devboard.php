<?php

return [

    /*
    | Where links in emails point (verification, password reset). One origin, no trailing
    | slash. Defaults to the first FRONTEND_URL entry.
    */
    'frontend_url' => rtrim((string) (env('APP_FRONTEND_URL') ?: trim(explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))[0])), '/'),

    /*
    | Public sign-up: "open" (default) or "closed". Closed refuses new accounts; existing
    | users are unaffected.
    */
    'registration' => in_array(env('REGISTRATION_MODE', 'open'), ['open', 'closed'], true)
        ? env('REGISTRATION_MODE', 'open')
        : 'open',

    // Sign-ups allowed per IP per day (on top of the per-minute auth limit).
    'registrations_per_ip_per_day' => (int) env('REGISTRATIONS_PER_IP_PER_DAY', 10),

    // Minutes a verification link stays valid.
    'verification_expire_minutes' => (int) env('VERIFICATION_EXPIRE_MINUTES', 1440),
];
