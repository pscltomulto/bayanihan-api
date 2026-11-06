<?php

use App\Http\Controllers\Admin\Auth\TwoFactorSetupController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Middleware\EndIdleAdminSession;
use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\HandleAdminInertiaRequests;
use App\Http\Middleware\RequireTwoFactor;
use Illuminate\Support\Facades\Route;

/*
| Sign-in, the 2FA challenge, sign-out and the 2FA endpoints are Fortify's
| (config/fortify.php). Everything here needs a signed-in, active staff
| member; everything but the setup page also a confirmed 2FA.
*/

Route::middleware(['web', EndIdleAdminSession::class, HandleAdminInertiaRequests::class, EnsureAdminActive::class, 'auth:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('two-factor/setup', TwoFactorSetupController::class)->name('two-factor.setup');

        Route::middleware(RequireTwoFactor::class)->group(function () {
            Route::get('/', DashboardController::class)->middleware('can:admin.dashboard')->name('dashboard');
        });
    });
