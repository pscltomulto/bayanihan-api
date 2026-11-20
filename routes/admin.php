<?php

use App\Http\Controllers\Admin\AdjustmentController;
use App\Http\Controllers\Admin\AdminLogController;
use App\Http\Controllers\Admin\Auth\AuthPageController;
use App\Http\Controllers\Admin\Auth\PasswordChangeController;
use App\Http\Controllers\Admin\Auth\TwoFactorSetupController;
use App\Http\Controllers\Admin\BarangayController;
use App\Http\Controllers\Admin\CashInController;
use App\Http\Controllers\Admin\CashOutController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DisputeController;
use App\Http\Controllers\Admin\DisputePhotoController;
use App\Http\Controllers\Admin\FraudFlagController;
use App\Http\Controllers\Admin\LedgerController;
use App\Http\Controllers\Admin\ModerationWordController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SettlementController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\TaskChatController;
use App\Http\Controllers\Admin\TaskController;
use App\Http\Controllers\Admin\TaskPhotoController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\Admin\VerificationImageController;
use App\Http\Middleware\AddAdminSecurityHeaders;
use App\Http\Middleware\EndIdleAdminSession;
use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\HandleAdminInertiaRequests;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTwoFactor;
use App\Services\ReportService;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;

/*
| Fortify (config/fortify.php) takes the sign-in, challenge and password
| form posts, sign-out and the 2FA endpoints. Two of the page routes keep
| the names Fortify redirects to (two-factor.login, password.confirm).
| Everything else needs a signed-in, active staff member; everything but
| the change-password page a password of their own; everything but those
| two pages also a confirmed 2FA.
*/

// Step-up for staff, settings, adjustment, payout, cash-out freeze and dispute ruling writes: a password confirmed in the last 15 minutes, not the 3-hour default.
$stepUp = RequirePassword::using('password.confirm', 900);

Route::middleware([AddAdminSecurityHeaders::class, 'web', EndIdleAdminSession::class, HandleAdminInertiaRequests::class, EnsureAdminActive::class])
    ->prefix('admin')
    ->group(function () {
        Route::middleware('guest:admin')->group(function () {
            Route::get('login', [AuthPageController::class, 'login'])->middleware('throttle:admin-requests')->name('admin.login');
            Route::get('two-factor-challenge', [AuthPageController::class, 'challenge'])->name('two-factor.login');
        });

        Route::get('user/confirm-password', [AuthPageController::class, 'confirmPassword'])->middleware('auth:admin')->name('password.confirm');
        // Replaces Fortify's own POST route (same URI and name, registered later) to add a limiter Fortify doesn't offer.
        Route::post('user/confirm-password', [ConfirmablePasswordController::class, 'store'])->middleware(['auth:admin', 'throttle:admin-confirm-password'])->name('password.confirm.store');
    });

Route::middleware([AddAdminSecurityHeaders::class, 'web', EndIdleAdminSession::class, HandleAdminInertiaRequests::class, EnsureAdminActive::class, 'auth:admin', 'throttle:admin-requests'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () use ($stepUp) {
        Route::get('password/change', [PasswordChangeController::class, 'show'])->name('password.change');
        Route::post('password/change', [PasswordChangeController::class, 'update'])->middleware('throttle:admin-confirm-password')->name('password.update');

        Route::middleware(RequirePasswordChange::class)->group(function () use ($stepUp) {
            Route::get('two-factor/setup', TwoFactorSetupController::class)->name('two-factor.setup');

            Route::middleware(RequireTwoFactor::class)->group(function () use ($stepUp) {
                Route::get('/', DashboardController::class)->middleware('can:admin.dashboard')->name('dashboard');

                Route::middleware('can:admin.verifications.review')->prefix('verifications')->name('verifications.')->group(function () {
                    Route::get('/', [VerificationController::class, 'index'])->name('index');
                    Route::get('{user}', [VerificationController::class, 'show'])->withTrashed()->name('show');
                    Route::get('{user}/images/{kind}', VerificationImageController::class)->whereIn('kind', ['id', 'selfie'])->middleware('throttle:admin-id-images')->withTrashed()->name('image');
                    Route::post('{user}/approve', [VerificationController::class, 'approve'])->withTrashed()->name('approve');
                    Route::post('{user}/reject', [VerificationController::class, 'reject'])->withTrashed()->name('reject');
                });

                Route::middleware('can:admin.disputes.view')->prefix('disputes')->name('disputes.')->group(function () use ($stepUp) {
                    Route::get('/', [DisputeController::class, 'index'])->name('index');
                    Route::get('{dispute}', [DisputeController::class, 'show'])->name('show');
                    Route::get('{dispute}/photos/{photo}', DisputePhotoController::class)->middleware('throttle:admin-work-photos')->name('photo');
                    Route::post('{dispute}/resolve', [DisputeController::class, 'resolve'])->middleware(['can:admin.disputes.resolve', $stepUp])->name('resolve');
                });

                Route::middleware('can:admin.reports.moderate')->group(function () {
                    Route::prefix('reports')->name('reports.')->group(function () {
                        Route::get('/', [ReportController::class, 'index'])->name('index');
                        Route::get('{type}/{target}', [ReportController::class, 'show'])->whereIn('type', ReportService::TYPES)->name('show');
                        Route::post('{type}/{target}/dismiss', [ReportController::class, 'dismiss'])->whereIn('type', ReportService::TYPES)->name('dismiss');
                    });

                    Route::prefix('tasks')->name('tasks.')->group(function () {
                        Route::post('{task}/hide', [ReportController::class, 'hide'])->name('hide');
                        Route::post('{task}/restore', [ReportController::class, 'restore'])->name('restore');
                        Route::post('{task}/approve', [ReportController::class, 'approve'])->name('approve');
                    });
                });

                Route::middleware('can:admin.users.view')->prefix('tasks')->name('tasks.')->group(function () {
                    Route::get('{task}', [TaskController::class, 'show'])->name('show');
                    Route::get('{task}/chat', TaskChatController::class)->name('chat');
                    Route::get('{task}/photos/{photo}', TaskPhotoController::class)->middleware('throttle:admin-work-photos')->name('photo');
                    Route::post('{task}/remove', [TaskController::class, 'remove'])->middleware('can:admin.tasks.remove')->name('remove');
                });

                Route::middleware('can:admin.users.view')->prefix('users')->name('users.')->group(function () use ($stepUp) {
                    Route::get('/', [UserController::class, 'index'])->name('index');
                    Route::get('{user}', [UserController::class, 'show'])->middleware('throttle:admin-user-pages')->name('show');
                    Route::post('{user}/warn', [UserController::class, 'warn'])->middleware('can:admin.users.warn')->name('warn');
                    Route::post('{user}/suspend', [UserController::class, 'suspend'])->middleware('can:admin.users.suspend')->name('suspend');
                    Route::post('{user}/reinstate', [UserController::class, 'reinstate'])->middleware(['can:admin.users.suspend', $stepUp])->name('reinstate');
                    Route::post('{user}/reset-tier', [UserController::class, 'resetTier'])->middleware('can:admin.users.reset_tier')->name('reset-tier');
                    Route::post('{user}/notes', [UserController::class, 'note'])->middleware('can:admin.users.note')->name('notes');
                    Route::post('{user}/cash-out-freeze', [FraudFlagController::class, 'freeze'])->middleware(['can:admin.fraud.manage', $stepUp])->name('cash-out-freeze');
                    Route::post('{user}/cash-out-unfreeze', [FraudFlagController::class, 'unfreeze'])->middleware(['can:admin.fraud.manage', $stepUp])->name('cash-out-unfreeze');
                });

                Route::get('logs', [AdminLogController::class, 'index'])->middleware('can:admin.logs.view')->name('logs.index');

                Route::middleware('can:admin.money.view')->group(function () use ($stepUp) {
                    Route::get('ledger', [LedgerController::class, 'index'])->name('ledger.index');
                    Route::get('cash-ins', [CashInController::class, 'index'])->name('cash-ins.index');
                    Route::get('cash-outs', [CashOutController::class, 'index'])->name('cash-outs.index');
                    Route::get('settlements', [SettlementController::class, 'index'])->middleware('throttle:admin-settlements')->name('settlements.index');

                    Route::middleware('can:admin.payouts.manage')->prefix('cash-outs')->name('cash-outs.')->group(function () use ($stepUp) {
                        Route::post('{cash_out}/retry', [CashOutController::class, 'retry'])->middleware($stepUp)->name('retry');
                        Route::post('{cash_out}/refund', [CashOutController::class, 'refund'])->middleware($stepUp)->name('refund');
                        Route::post('{cash_out}/release', [CashOutController::class, 'release'])->middleware($stepUp)->name('release');
                        Route::post('{cash_out}/reprocess-events', [CashOutController::class, 'reprocessEvents'])->name('reprocess-events');
                    });
                });

                Route::middleware('can:admin.adjustments.request')->prefix('adjustments')->name('adjustments.')->group(function () use ($stepUp) {
                    Route::get('/', [AdjustmentController::class, 'index'])->name('index');
                    Route::get('create', [AdjustmentController::class, 'create'])->name('create');
                    Route::post('/', [AdjustmentController::class, 'store'])->middleware($stepUp)->name('store');
                    Route::post('{adjustment}/approve', [AdjustmentController::class, 'approve'])->middleware(['can:admin.adjustments.approve', $stepUp])->name('approve');
                    Route::post('{adjustment}/reject', [AdjustmentController::class, 'reject'])->middleware(['can:admin.adjustments.approve', $stepUp])->name('reject');
                });

                Route::middleware('can:admin.fraud.manage')->prefix('fraud-flags')->name('fraud-flags.')->group(function () use ($stepUp) {
                    Route::get('/', [FraudFlagController::class, 'index'])->name('index');
                    Route::post('{flag}/clear', [FraudFlagController::class, 'clear'])->middleware($stepUp)->name('clear');
                    Route::post('{flag}/action', [FraudFlagController::class, 'action'])->name('action');
                });

                Route::middleware('can:admin.settings.view')->prefix('settings')->name('settings.')->group(function () use ($stepUp) {
                    Route::get('/', [SettingController::class, 'index'])->name('index');
                    Route::put('{group}', [SettingController::class, 'update'])->middleware(['can:admin.settings.edit', $stepUp])->name('update');
                });

                Route::middleware('can:admin.moderation_words.edit')->prefix('moderation-words')->name('moderation-words.')->group(function () {
                    Route::get('/', [ModerationWordController::class, 'index'])->name('index');
                    Route::post('/', [ModerationWordController::class, 'store'])->name('store');
                    Route::put('{word}', [ModerationWordController::class, 'update'])->whereNumber('word')->name('update');
                    Route::delete('{word}', [ModerationWordController::class, 'destroy'])->whereNumber('word')->name('destroy');
                });

                Route::middleware('can:admin.reference_data.edit')->group(function () {
                    Route::prefix('categories')->name('categories.')->group(function () {
                        Route::get('/', [CategoryController::class, 'index'])->name('index');
                        Route::post('/', [CategoryController::class, 'store'])->name('store');
                        Route::put('{category}', [CategoryController::class, 'update'])->name('update');
                    });

                    Route::prefix('barangays')->name('barangays.')->group(function () {
                        Route::get('/', [BarangayController::class, 'index'])->name('index');
                        Route::post('/', [BarangayController::class, 'store'])->name('store');
                        Route::put('{barangay}', [BarangayController::class, 'update'])->name('update');
                    });
                });

                Route::middleware('can:admin.staff.manage')->prefix('staff')->name('staff.')->group(function () use ($stepUp) {
                    Route::get('/', [StaffController::class, 'index'])->name('index');
                    Route::get('{staff}', [StaffController::class, 'show'])->whereNumber('staff')->name('show');

                    Route::middleware($stepUp)->group(function () {
                        Route::post('/', [StaffController::class, 'store'])->name('store');
                        Route::put('{staff}', [StaffController::class, 'update'])->whereNumber('staff')->name('update');
                        Route::post('{staff}/deactivate', [StaffController::class, 'deactivate'])->whereNumber('staff')->name('deactivate');
                        Route::post('{staff}/reactivate', [StaffController::class, 'reactivate'])->whereNumber('staff')->name('reactivate');
                        Route::post('{staff}/reset-two-factor', [StaffController::class, 'resetTwoFactor'])->whereNumber('staff')->name('reset-two-factor');
                        Route::post('{staff}/password', [StaffController::class, 'resetPassword'])->whereNumber('staff')->name('reset-password');
                    });
                });
            });
        });
    });
