<?php

use App\Enums\PaymentProvider;
use App\Http\Controllers\FakeGateway\FakeCheckoutController;
use App\Http\Middleware\EnsureFakeGatewayUsable;
use Illuminate\Support\Facades\Route;

// Public web routes: only the fake provider's checkout page, never in production.
// The admin console lives in routes/admin.php.

if (PaymentProvider::Fake->isUsable()) {
    Route::middleware([EnsureFakeGatewayUsable::class, 'throttle:fake-checkout', 'signed'])->prefix('fake-gateway')->name('fake-gateway.')->group(function () {
        Route::get('checkout/{ref}', [FakeCheckoutController::class, 'show'])->name('checkout.show');
        Route::post('checkout/{ref}', [FakeCheckoutController::class, 'submit'])->name('checkout.submit');
    });
}
