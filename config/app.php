<?php

declare(strict_types=1);

return [
    'name'  => env('APP_NAME', 'Photos.mv'),
    'env'   => env('APP_ENV', 'local'),
    'debug' => (bool) env('APP_DEBUG', true),
    'url'   => rtrim((string) env('APP_URL', 'http://localhost/photoshare/public'), '/'),

    'timezone' => 'Indian/Maldives',
    'locale'   => env('APP_LOCALE', 'en'),
    'locales'  => ['en' => 'English', 'dv' => 'ދިވެހި'],

    // Secure cookies must be off on plain-HTTP localhost or the browser drops them.
    'secure_cookies' => (bool) env('APP_SECURE_COOKIES', false),

    // Only these peers may set X-Forwarded-For. Empty = trust nobody.
    'trusted_proxies' => array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))),

    'jwt' => [
        'secret'         => (string) env('JWT_SECRET', ''),
        'algo'           => 'HS256',
        'issuer'         => env('JWT_ISSUER', 'photos.mv'),
        'access_ttl'     => (int) env('JWT_ACCESS_TTL', 900),        // 15 minutes
        'refresh_ttl'    => (int) env('JWT_REFRESH_TTL', 2592000),   // 30 days
    ],

    'google' => [
        'client_id'     => (string) env('GOOGLE_CLIENT_ID', ''),
        'client_secret' => (string) env('GOOGLE_CLIENT_SECRET', ''),
        'redirect_uri'  => (string) env('GOOGLE_REDIRECT_URI', ''),
    ],

    'rate_limits' => [
        // requests => per seconds
        'auth'   => ['max' => 10,   'window' => 300],
        'upload' => ['max' => 600,  'window' => 60],
        'api'    => ['max' => 300,  'window' => 60],

        // Share-link password attempts get their own, more generous budget.
        // Sharing the 'auth' bucket meant several guests behind one office NAT
        // locked each other out of a gallery — and out of signing in. Brute
        // force is already impractical: the token is unguessable and the
        // password is hashed with a deliberate work factor.
        'share'  => ['max' => 30,   'window' => 300],
    ],
];
