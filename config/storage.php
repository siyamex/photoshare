<?php

declare(strict_types=1);

return [
    // 'spaces' talks to DigitalOcean; 'local' writes under storage/public so the
    // whole pipeline can be exercised without cloud credentials.
    'driver' => env('STORAGE_DRIVER', 'local'),

    'spaces' => [
        'key'      => (string) env('DO_SPACES_KEY', ''),
        'secret'   => (string) env('DO_SPACES_SECRET', ''),
        'region'   => (string) env('DO_SPACES_REGION', 'sgp1'),
        'bucket'   => (string) env('DO_SPACES_BUCKET', ''),
        'endpoint' => (string) env('DO_SPACES_ENDPOINT', 'https://sgp1.digitaloceanspaces.com'),
        // Set to your CDN edge hostname to serve public derivatives cheaply.
        'cdn_url'  => rtrim((string) env('DO_SPACES_CDN_URL', ''), '/'),
    ],

    'local' => [
        'root' => storage_path('public'),
        'url'  => rtrim((string) env('APP_URL', 'http://localhost/photoshare/public'), '/') . '/storage',
    ],

    // Presigned GET lifetime for originals and private derivatives.
    'signed_url_ttl' => (int) env('SIGNED_URL_TTL', 900),

    'chunks' => [
        'path'           => storage_path('chunks'),
        // Sessions with no activity for this long are garbage-collected.
        'stale_after'    => (int) env('UPLOAD_CHUNK_STALE', 86400),
        'max_chunk_size' => 8 * 1024 * 1024,
    ],

    /*
     * Default bytes per role.
     *
     * These are live defaults, not snapshots: a user row stores 0 to mean
     * "inherit whatever this role's default currently is", so editing the
     * numbers here changes every account that has not been given an explicit
     * quota in the admin panel. A per-user override always wins.
     */
    'quotas' => [
        'guest'        => 0,
        'customer'     => 2 * 1024 ** 3,
        'business'     => 50 * 1024 ** 3,
        'photographer' => 2 * 1024 ** 3,
        'admin'        => 500 * 1024 ** 3,
        'super_admin'  => 0, // 0 = unlimited for super admin
    ],
];
