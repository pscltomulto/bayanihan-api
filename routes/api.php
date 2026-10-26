<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeTaskController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskPhotoController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VerificationController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RejectClosedAccount;
use App\Http\Middleware\TouchLastActive;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::post('auth/otp/request', [AuthController::class, 'requestOtp'])->name('auth.otp.request');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->name('auth.otp.verify');

    Route::middleware(['auth:sanctum', RejectClosedAccount::class, TouchLastActive::class])->group(function () {
        Route::delete('auth/token', [AuthController::class, 'destroyToken'])->name('auth.token.destroy');
        Route::post('auth/tokens/revoke-all', [AuthController::class, 'revokeAllTokens'])->name('auth.tokens.revoke-all');

        Route::get('me', [MeController::class, 'show'])->name('me.show');
        Route::post('me/devices', [DeviceController::class, 'store'])->name('me.devices.store');
        Route::get('me/verification', [VerificationController::class, 'show'])->name('me.verification.show');
        Route::get('me/tasks', [MeTaskController::class, 'tasks'])->name('me.tasks.index');
        Route::get('me/jobs', [MeTaskController::class, 'jobs'])->name('me.jobs.index');
        Route::get('users/{ulid}', [UserController::class, 'show'])->whereUlid('ulid')->name('users.show');
        Route::get('tasks/quote', [TaskController::class, 'quote'])->middleware('throttle:task-quotes')->name('tasks.quote');
        Route::get('tasks', [TaskController::class, 'index'])->middleware('throttle:feed')->name('tasks.index');
        Route::get('tasks/{task}', [TaskController::class, 'show'])->whereUlid('task')->name('tasks.show');

        // Suspended users are read-only (decision 0003 #2).
        Route::middleware(EnsureUserIsActive::class)->group(function () {
            Route::patch('me', [MeController::class, 'update'])->name('me.update');
            Route::post('me/photo', [MeController::class, 'updatePhoto'])
                ->middleware('throttle:photo-uploads')
                ->name('me.photo.store');
            Route::put('me/skills', [MeController::class, 'updateSkills'])->name('me.skills.update');
            Route::post('me/verification', [VerificationController::class, 'store'])
                ->middleware('throttle:verification-submissions')
                ->name('me.verification.store');

            Route::post('tasks', [TaskController::class, 'store'])->middleware('throttle:task-writes')->name('tasks.store');
            Route::post('tasks/{task}/cancel', [TaskController::class, 'cancel'])->middleware('throttle:task-writes')->name('tasks.cancel');
            Route::post('tasks/{task}/photos', [TaskPhotoController::class, 'store'])
                ->middleware('throttle:task-photo-uploads')
                ->name('tasks.photos.store');
        });
    });
});
