<?php

return [
    // Swagger/OpenAPI docs are a separate, simpler gate than the admin
    // panel: one shared operator credential, not a real CRM user - see
    // App\Http\Middleware\EnsureSwaggerBasicAuth. "admin"/"admin" by
    // default for local testing; change via env for anything beyond that.
    'basic_auth' => [
        'username' => env('SWAGGER_BASIC_USER', 'admin'),
        'password' => env('SWAGGER_BASIC_PASSWORD', 'admin'),
    ],
];
