<?php

declare(strict_types=1);

return [
    // SMTP transport. Everything here can be overridden at runtime from the
    // admin panel (Settings > Mail); .env is the fallback.
    'host'         => (string) env('MAIL_HOST', ''),
    'port'         => (int) env('MAIL_PORT', 587),
    'encryption'   => (string) env('MAIL_ENCRYPTION', 'tls'), // none | tls | ssl
    'username'     => (string) env('MAIL_USERNAME', ''),
    'password'     => (string) env('MAIL_PASSWORD', ''),
    'from_address' => (string) env('MAIL_FROM_ADDRESS', ''),
    'from_name'    => (string) env('MAIL_FROM_NAME', env('APP_NAME', 'Photos.mv')),

    // Links in emails expire after this many minutes.
    'reset_ttl_minutes'  => (int) env('MAIL_RESET_TTL', 60),
    'verify_ttl_minutes' => (int) env('MAIL_VERIFY_TTL', 60 * 24),
];
