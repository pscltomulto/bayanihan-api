<?php

use App\Http\Controllers\Admin\Auth\LoginController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Middleware\HandleAdminInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', HandleAdminInertiaRequests::class])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('login', [LoginController::class, 'create'])->name('login');

        Route::middleware('auth:admin')->group(function () {
            Route::get('/', DashboardController::class)->name('dashboard');
        });
    });
