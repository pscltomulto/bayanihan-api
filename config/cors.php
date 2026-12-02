<?php

use App\Support\FrontendOrigins;

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing
    |--------------------------------------------------------------------------
    |
    | Only the PWA's origins (FRONTEND_URLS) may call the API from a browser,
    | with credentials, so the app session cookie travels. Retry-After is
    | exposed so a script can read a 429's wait time, and ETag so it can
    | revalidate the reference lists with If-None-Match.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => FrontendOrigins::resolve(env('FRONTEND_URLS'), env('APP_ENV')),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Content-Type', 'X-Requested-With', 'X-CSRF-TOKEN', 'X-Device-Id', 'Idempotency-Key', 'X-Socket-Id', 'If-None-Match'],

    'exposed_headers' => ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'ETag'],

    'max_age' => 600,

    'supports_credentials' => true,

];
