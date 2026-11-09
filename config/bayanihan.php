<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform user
    |--------------------------------------------------------------------------
    |
    | The system user that owns the platform wallet (fees). It is created by
    | the seeder with status "closed" and found by this phone number.
    |
    */

    'platform_user_phone' => '+630000000000',

    /*
    |--------------------------------------------------------------------------
    | Owner admin
    |--------------------------------------------------------------------------
    |
    | The first admin_users row (role "owner"), created by the seeder only
    | when all three values are set.
    |
    */

    'owner_admin' => [
        'name' => env('ADMIN_OWNER_NAME'),
        'email' => env('ADMIN_OWNER_EMAIL'),
        'password' => env('ADMIN_OWNER_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | OTP sender
    |--------------------------------------------------------------------------
    |
    | "log" writes codes to the application log (local only), "fake" keeps
    | them in memory (tests). Both are refused in production, so a real SMS
    | driver must be configured there before the app can send a code.
    |
    */

    'otp' => [
        'driver' => env('OTP_DRIVER', 'log'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Push sender
    |--------------------------------------------------------------------------
    |
    | "fcm" sends through the FCM HTTP v1 API with the service-account JSON
    | at "credentials". "log" writes a line per push (local only), "fake"
    | records them in memory (tests). Both are refused in production.
    |
    */

    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        'fcm' => [
            'project_id' => env('FCM_PROJECT_ID'),
            'credentials' => env('FCM_CREDENTIALS'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | App token idle expiry
    |--------------------------------------------------------------------------
    |
    | A Sanctum token stops working this many days after it was last used
    | (or created, if never used). Each use rolls the window forward.
    |
    */

    'token_idle_days' => 90,

    /*
    |--------------------------------------------------------------------------
    | Payments live
    |--------------------------------------------------------------------------
    |
    | False until a real payment provider is wired (Phase 9). While false the
    | console shows today's cash-ins and cash-outs as 0, "Payments not live".
    |
    */

    'payments_live' => (bool) env('PAYMENTS_LIVE', false),

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Comma-separated IPs or CIDRs of the load balancers in front of the app.
    | Empty trusts none, so X-Forwarded-For can't fake the client IP used by
    | the OTP rate limits.
    |
    */

    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

];
