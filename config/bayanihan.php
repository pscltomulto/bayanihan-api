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
    | App token idle expiry
    |--------------------------------------------------------------------------
    |
    | A Sanctum token stops working this many days after it was last used
    | (or created, if never used). Each use rolls the window forward.
    |
    */

    'token_idle_days' => 90,

];
