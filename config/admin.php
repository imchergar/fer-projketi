<?php

return [
    // Shared operator credential for /docs (Swagger) and /admin/* - see
    // App\Http\Middleware\EnsureBasicAdminAuth. "admin"/"admin" by default
    // for local testing; change via env for anything beyond that.
    'basic_auth' => [
        'username' => env('ADMIN_BASIC_USER', 'admin'),
        'password' => env('ADMIN_BASIC_PASSWORD', 'admin'),
    ],
];
