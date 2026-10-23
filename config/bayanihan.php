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

];
