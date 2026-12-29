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

    /*
    | Attachments are stored in the database (see AttachmentFiles), so their total size
    | counts against the database's storage. Limits: one file, one workspace, everything.
    */
    'attachments' => [
        'max_file_kb' => (int) env('ATTACHMENT_MAX_FILE_KB', 10240),
        'workspace_quota_mb' => (int) env('ATTACHMENT_WORKSPACE_QUOTA_MB', 50),
        'total_quota_mb' => (int) env('ATTACHMENT_TOTAL_QUOTA_MB', 200),
        // Minutes a download link stays valid.
        'link_minutes' => (int) env('ATTACHMENT_LINK_MINUTES', 120),
    ],
];
