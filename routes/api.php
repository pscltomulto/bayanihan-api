<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Middleware\TouchLastActive;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::post('auth/otp/request', [AuthController::class, 'requestOtp'])->name('auth.otp.request');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->name('auth.otp.verify');

    Route::middleware(['auth:sanctum', TouchLastActive::class])->group(function () {
        Route::delete('auth/token', [AuthController::class, 'destroyToken'])->name('auth.token.destroy');

        Route::get('me', [MeController::class, 'show'])->name('me.show');
    });
});
