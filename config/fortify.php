<?php

use App\Http\Middleware\EndIdleAdminSession;
use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\HandleAdminInertiaRequests;
use Laravel\Fortify\Features;

/*
| Fortify serves only the admin console (decision 0008, Q2): the admin guard
| under /admin, two-factor authentication with confirmation, nothing else.
| The pages it shows are Inertia pages registered in FortifyServiceProvider.
*/

return [
    'guard' => 'admin',
    'middleware' => ['web', EndIdleAdminSession::class, HandleAdminInertiaRequests::class, EnsureAdminActive::class],
    'auth_middleware' => 'auth',
    'passwords' => 'admin_users',
    'username' => 'email',
    'email' => 'email',
    'views' => true,
    'home' => '/admin',
    'prefix' => 'admin',
    'domain' => null,
    'lowercase_usernames' => true,
    'limiters' => [
        'login' => 'admin-login',
        'two-factor' => 'admin-two-factor',
    ],
    'redirects' => [
        'login' => '/admin',
        'logout' => '/admin/login',
        'password-confirmation' => '/admin/two-factor/setup',
    ],
    'features' => [
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],
];
