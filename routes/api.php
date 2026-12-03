<?php

use App\Enums\PaymentProvider;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\ApplicationPhotoController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CashInController;
use App\Http\Controllers\Api\V1\CashOutController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\DisputeController;
use App\Http\Controllers\Api\V1\DisputeEvidenceController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeApplicationController;
use App\Http\Controllers\Api\V1\MeConsentController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeNotificationController;
use App\Http\Controllers\Api\V1\MeTaskController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\PayoutAccountController;
use App\Http\Controllers\Api\V1\ReferenceListController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\TaskApplicationController;
use App\Http\Controllers\Api\V1\TaskCancelRequestController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskDisputeController;
use App\Http\Controllers\Api\V1\TaskMessageController;
use App\Http\Controllers\Api\V1\TaskPhotoController;
use App\Http\Controllers\Api\V1\TaskRatingController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserRatingController;
use App\Http\Controllers\Api\V1\VerificationController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WorkPhotoController;
use App\Http\Middleware\EnsureConsentCurrent;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RejectClosedAccount;
use App\Http\Middleware\TouchLastActive;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->middleware('throttle:health')->name('health');

    Route::get('auth/csrf', [AuthController::class, 'csrf'])->middleware('throttle:auth-csrf')->name('auth.csrf');
    Route::post('auth/otp/request', [AuthController::class, 'requestOtp'])->name('auth.otp.request');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->name('auth.otp.verify');

    // No auth: the temporary signed URL is the permission (decision 0005 #10).
    Route::get('applications/{application}/photos/{sort}', [ApplicationPhotoController::class, 'show'])
        ->whereUlid('application')->whereNumber('sort')->middleware(['signed', 'throttle:application-photos'])->name('applications.photos.show');
    Route::get('tasks/{task}/work-photos/{kind}/{sort}', [WorkPhotoController::class, 'show'])
        ->whereUlid('task')->whereIn('kind', ['before', 'after'])->whereNumber('sort')->middleware(['signed', 'throttle:work-photos'])->name('tasks.work-photos.show');
    Route::get('tasks/{task}/messages/{message}/image', [TaskMessageController::class, 'image'])
        ->whereUlid('task')->whereUlid('message')->middleware(['signed', 'throttle:work-photos'])->name('tasks.messages.image');
    Route::get('disputes/{dispute}/evidence/{evidence}', [DisputeEvidenceController::class, 'show'])
        ->whereUlid('dispute')->whereUlid('evidence')->middleware(['signed', 'throttle:dispute-photos'])->name('disputes.evidence.show');

    // No auth: the provider's signature is the permission; checked in PaymentWebhookService.
    Route::post('webhooks/{provider}', PaymentWebhookController::class)
        ->whereIn('provider', array_column(PaymentProvider::cases(), 'value'))->middleware('throttle:payment-webhooks')->name('webhooks.store');

    Route::middleware(['auth:sanctum', RejectClosedAccount::class, TouchLastActive::class])->group(function () {
        Route::delete('auth/token', [AuthController::class, 'destroyToken'])->middleware('throttle:auth-tokens')->name('auth.token.destroy');
        Route::post('auth/tokens/revoke-all', [AuthController::class, 'revokeAllTokens'])->middleware('throttle:auth-tokens')->name('auth.tokens.revoke-all');

        Route::get('me', [MeController::class, 'show'])->middleware('throttle:api-reads')->name('me.show');
        Route::get('barangays', [ReferenceListController::class, 'barangays'])->middleware('throttle:api-reads')->name('barangays.index');
        Route::get('categories', [ReferenceListController::class, 'categories'])->middleware('throttle:api-reads')->name('categories.index');
        Route::post('me/consents', [MeConsentController::class, 'store'])->middleware('throttle:profile-writes')->name('me.consents.store');
        // Suspended users still register devices to get notices (decision 0003), but
        // nobody stores a device identifier before accepting the Privacy notice (0012).
        Route::post('me/devices', [DeviceController::class, 'store'])->middleware([EnsureConsentCurrent::class, 'throttle:devices'])->name('me.devices.store');
        Route::get('me/verification', [VerificationController::class, 'show'])->middleware('throttle:api-reads')->name('me.verification.show');
        Route::get('me/tasks', [MeTaskController::class, 'tasks'])->middleware('throttle:api-reads')->name('me.tasks.index');
        Route::get('me/jobs', [MeTaskController::class, 'jobs'])->middleware('throttle:api-reads')->name('me.jobs.index');
        Route::get('users/{ulid}', [UserController::class, 'show'])->whereUlid('ulid')->middleware('throttle:profile-reads')->name('users.show');
        Route::get('users/{ulid}/ratings', [UserRatingController::class, 'index'])->whereUlid('ulid')->middleware('throttle:profile-reads')->name('users.ratings.index');
        Route::get('tasks/quote', [TaskController::class, 'quote'])->middleware('throttle:task-quotes')->name('tasks.quote');
        Route::get('tasks', [TaskController::class, 'index'])->middleware('throttle:feed')->name('tasks.index');
        Route::get('tasks/{task}', [TaskController::class, 'show'])->whereUlid('task')->middleware('throttle:api-reads')->name('tasks.show');
        Route::get('tasks/{task}/applications', [TaskApplicationController::class, 'index'])->whereUlid('task')->middleware('throttle:api-reads')->name('tasks.applications.index');
        Route::get('applications/{application}', [ApplicationController::class, 'show'])->whereUlid('application')->middleware('throttle:api-reads')->name('applications.show');
        Route::get('applications/{application}/messages', [ApplicationController::class, 'messages'])->whereUlid('application')->middleware('throttle:api-reads')->name('applications.messages.index');
        Route::get('me/applications', [MeApplicationController::class, 'index'])->middleware('throttle:api-reads')->name('me.applications.index');
        Route::get('me/notifications', [MeNotificationController::class, 'index'])->middleware('throttle:api-reads')->name('me.notifications.index');
        Route::get('wallet', [WalletController::class, 'show'])->middleware('throttle:wallet-reads')->name('wallet.show');
        Route::get('wallet/history', [WalletController::class, 'history'])->middleware('throttle:wallet-reads')->name('wallet.history');
        Route::get('wallet/payout-accounts', [PayoutAccountController::class, 'index'])->middleware('throttle:wallet-reads')->name('wallet.payout-accounts.index');
        Route::get('wallet/cash-ins/{cashIn}', [CashInController::class, 'show'])
            ->whereUlid('cashIn')->middleware('throttle:wallet-reads')->name('wallet.cash-ins.show');
        Route::get('wallet/cash-outs/{cashOut}', [CashOutController::class, 'show'])
            ->whereUlid('cashOut')->middleware('throttle:wallet-reads')->name('wallet.cash-outs.show');
        Route::post('me/notifications/read', [MeNotificationController::class, 'read'])
            ->middleware('throttle:notification-reads')->name('me.notifications.read');
        Route::get('disputes/{dispute}', [DisputeController::class, 'show'])->whereUlid('dispute')->middleware('throttle:api-reads')->name('disputes.show');
        Route::get('tasks/{task}/messages', [TaskMessageController::class, 'index'])->whereUlid('task')->middleware('throttle:api-reads')->name('tasks.messages.index');
        Route::post('tasks/{task}/messages/read', [TaskMessageController::class, 'read'])
            ->whereUlid('task')->middleware('throttle:chat-reads')->name('tasks.messages.read');

        // Suspended users are read-only (decision 0003 #2); the rest write only
        // after accepting the current Terms and Privacy notice (decision 0012).
        Route::middleware([EnsureUserIsActive::class, EnsureConsentCurrent::class])->group(function () {
            Route::patch('me', [MeController::class, 'update'])->middleware('throttle:profile-writes')->name('me.update');
            Route::post('me/photo', [MeController::class, 'updatePhoto'])
                ->middleware('throttle:photo-uploads')
                ->name('me.photo.store');
            Route::put('me/skills', [MeController::class, 'updateSkills'])->middleware('throttle:profile-writes')->name('me.skills.update');
            Route::post('me/verification', [VerificationController::class, 'store'])
                ->middleware('throttle:verification-submissions')
                ->name('me.verification.store');

            Route::post('tasks', [TaskController::class, 'store'])->middleware('throttle:task-writes')->name('tasks.store');
            Route::post('tasks/{task}/cancel', [TaskController::class, 'cancel'])->middleware('throttle:task-writes')->name('tasks.cancel');
            Route::post('tasks/{task}/photos', [TaskPhotoController::class, 'store'])
                ->middleware('throttle:task-photo-uploads')
                ->name('tasks.photos.store');

            Route::post('tasks/{task}/applications', [TaskApplicationController::class, 'store'])
                ->whereUlid('task')->middleware('throttle:applications')->name('tasks.applications.store');
            Route::post('tasks/{task}/applications/close', [TaskApplicationController::class, 'close'])
                ->whereUlid('task')->middleware('throttle:application-decisions')->name('tasks.applications.close');
            Route::post('tasks/{task}/withdraw', [TaskController::class, 'withdraw'])
                ->whereUlid('task')->middleware('throttle:application-decisions')->name('tasks.withdraw');
            Route::delete('applications/{application}', [ApplicationController::class, 'destroy'])
                ->whereUlid('application')->middleware('throttle:applications')->name('applications.destroy');
            Route::post('applications/{application}/shortlist', [ApplicationController::class, 'shortlist'])
                ->whereUlid('application')->middleware('throttle:application-decisions')->name('applications.shortlist');
            Route::post('applications/{application}/accept', [ApplicationController::class, 'accept'])
                ->whereUlid('application')->middleware('throttle:application-decisions')->name('applications.accept');
            Route::post('applications/{application}/messages', [ApplicationController::class, 'storeMessage'])
                ->whereUlid('application')->middleware('throttle:application-messages')->name('applications.messages.store');
            Route::post('tasks/{task}/start', [TaskController::class, 'start'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.start');
            Route::post('tasks/{task}/proof', [TaskController::class, 'proof'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.proof');
            Route::post('tasks/{task}/confirm', [TaskController::class, 'confirm'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.confirm');
            Route::post('tasks/{task}/cancel-request', [TaskCancelRequestController::class, 'store'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.cancel-request.store');
            Route::post('tasks/{task}/cancel-request/accept', [TaskCancelRequestController::class, 'accept'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.cancel-request.accept');
            Route::delete('tasks/{task}/cancel-request', [TaskCancelRequestController::class, 'destroy'])
                ->whereUlid('task')->middleware('throttle:task-work')->name('tasks.cancel-request.destroy');
            Route::post('tasks/{task}/rating', [TaskRatingController::class, 'store'])
                ->whereUlid('task')->middleware('throttle:ratings')->name('tasks.rating');
            Route::post('tasks/{task}/dispute', [TaskDisputeController::class, 'store'])
                ->whereUlid('task')->middleware('throttle:disputes')->name('tasks.dispute');
            Route::post('disputes/{dispute}/statement', [DisputeController::class, 'statement'])
                ->whereUlid('dispute')->middleware('throttle:disputes')->name('disputes.statement');
            Route::post('disputes/{dispute}/evidence', [DisputeController::class, 'evidence'])
                ->whereUlid('dispute')->middleware('throttle:disputes')->name('disputes.evidence.store');
            Route::post('wallet/cash-ins', [CashInController::class, 'store'])->middleware('throttle:cash-ins')->name('wallet.cash-ins.store');
            Route::post('wallet/cash-outs', [CashOutController::class, 'store'])->middleware('throttle:cash-outs')->name('wallet.cash-outs.store');
            Route::post('wallet/payout-accounts', [PayoutAccountController::class, 'store'])
                ->middleware('throttle:payout-accounts')->name('wallet.payout-accounts.store');
            Route::patch('wallet/payout-accounts/{payoutAccount}', [PayoutAccountController::class, 'update'])
                ->whereUlid('payoutAccount')->middleware('throttle:payout-accounts')->name('wallet.payout-accounts.update');
            Route::delete('wallet/payout-accounts/{payoutAccount}', [PayoutAccountController::class, 'destroy'])
                ->whereUlid('payoutAccount')->middleware('throttle:payout-accounts')->name('wallet.payout-accounts.destroy');
            Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:reports')->name('reports.store');
            Route::post('tasks/{task}/messages', [TaskMessageController::class, 'store'])
                ->whereUlid('task')->middleware(['throttle:chat-messages', 'throttle:chat-images'])->name('tasks.messages.store');
        });
    });
});
