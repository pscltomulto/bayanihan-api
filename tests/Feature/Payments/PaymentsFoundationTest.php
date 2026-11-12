<?php

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Enums\CashOutStatus;
use App\Enums\NotificationKind;
use App\Exceptions\Domain\CashOutNotRetryable;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\InvalidPayload;
use App\Exceptions\Domain\InvalidSignature;
use App\Exceptions\Domain\PaymentProviderUnavailable;
use App\Exceptions\Domain\PaymentsNotLive;
use App\Exceptions\Domain\PayoutAccountCoolingDown;
use App\Exceptions\Domain\ReverifyRequired;
use App\Http\Middleware\HandleAdminInertiaRequests;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 1: the Phase 9 enums, exceptions and payments config.
|
| Contract assumed (plan task 1, routes, request/response shapes):
|   PaymentsNotLive              503 PAYMENTS_NOT_LIVE             errors {}
|   PaymentProviderUnavailable   502 PAYMENT_PROVIDER_UNAVAILABLE  errors {}
|   ReverifyRequired             403 REVERIFY_REQUIRED             errors {}
|   PayoutAccountCoolingDown     409 PAYOUT_ACCOUNT_COOLING_DOWN   errors {available_at} (first constructor argument, ISO 8601 UTC)
|   InvalidSignature             401 INVALID_SIGNATURE             errors {}
|   InvalidPayload               400 INVALID_PAYLOAD               errors {}
|   CashOutNotRetryable          409 CASH_OUT_NOT_RETRYABLE        errors {}
| All extend App\Exceptions\Domain\DomainException, so the API envelope and the
| console's error flash render them like every other domain exception.
*/

dataset('phase 9 exceptions', [
    'payments not live' => [fn () => new PaymentsNotLive, 503, 'PAYMENTS_NOT_LIVE', []],
    'provider unavailable' => [fn () => new PaymentProviderUnavailable, 502, 'PAYMENT_PROVIDER_UNAVAILABLE', []],
    'reverify required' => [fn () => new ReverifyRequired, 403, 'REVERIFY_REQUIRED', []],
    'payout account cooling down' => [fn () => new PayoutAccountCoolingDown('2026-11-13T03:00:00Z'), 409, 'PAYOUT_ACCOUNT_COOLING_DOWN', ['available_at' => '2026-11-13T03:00:00Z']],
    'invalid signature' => [fn () => new InvalidSignature, 401, 'INVALID_SIGNATURE', []],
    'invalid payload' => [fn () => new InvalidPayload, 400, 'INVALID_PAYLOAD', []],
    'cash-out not retryable' => [fn () => new CashOutNotRetryable, 409, 'CASH_OUT_NOT_RETRYABLE', []],
]);

it('renders each Phase 9 domain exception in the API envelope with its status, code and errors (:dataset)', function (Closure $make, int $status, string $code, array $errors) {
    Route::middleware('api')->get('api/v1/_test/phase9', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase9');

    assertErrorShape($response, $status, $code);
    expect($response->json('errors'))->toBe($errors)
        ->and($response->json('message'))->not->toBe('');
})->with('phase 9 exceptions');

it('extends the domain exception base class (:dataset)', function (Closure $make) {
    expect($make())->toBeInstanceOf(DomainException::class);
})->with('phase 9 exceptions');

it('renders a console refusal as a redirect back with the code in the error flash (:dataset)', function (Closure $make, int $status, string $code) {
    Route::middleware(['web', HandleAdminInertiaRequests::class, 'auth:admin'])->post('admin/_test/phase9', fn () => throw $make());

    AF::assertFlashError(AF::post(AF::staff('admin'), '/admin/_test/phase9'), $code);
})->with('phase 9 exceptions');

it('adds the held cash-out status (D7)', function () {
    expect(CashOutStatus::from('held'))->toBe(CashOutStatus::Held)
        ->and(array_map(fn (CashOutStatus $s) => $s->value, CashOutStatus::cases()))
        ->toEqualCanonicalizing(['requested', 'held', 'processing', 'paid', 'failed', 'reversed']);
});

it('adds the payout_refund admin action and the payouts.manage ability', function () {
    expect(AdminAction::from('payout_refund'))->toBe(AdminAction::PayoutRefund)
        ->and(AdminAbility::from('payouts.manage'))->toBe(AdminAbility::PayoutsManage);
});

it('gives payouts.manage to owners and admins, never to moderators', function () {
    expect(AdminRole::Owner->can(AdminAbility::PayoutsManage))->toBeTrue()
        ->and(AdminRole::Admin->can(AdminAbility::PayoutsManage))->toBeTrue()
        ->and(AdminRole::Moderator->can(AdminAbility::PayoutsManage))->toBeFalse();
});

it('adds the payout_account_added notification kind (Q9)', function () {
    expect(NotificationKind::from('payout_account_added'))->toBe(NotificationKind::PayoutAccountAdded);
});

it('defaults the payments driver to fake, the fake fee to 2.5 % and payments to not live', function () {
    $config = require base_path('config/bayanihan.php');

    expect($config['payments']['driver'])->toBe(env('PAYMENTS_DRIVER', 'fake'))
        ->and($config['payments']['fake']['fee_percent_tenths'])->toBe(25)
        ->and(array_key_exists('webhook_secret', $config['payments']['fake']))->toBeTrue()
        ->and(config('bayanihan.payments_live'))->toBeFalse();
});

it('documents PAYMENTS_LIVE=false, PAYMENTS_DRIVER and the fake webhook secret in .env.example', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect($example)->toMatch('/^PAYMENTS_LIVE=false$/m')
        ->toMatch('/^PAYMENTS_DRIVER=fake$/m')
        ->toMatch('/^FAKE_GATEWAY_WEBHOOK_SECRET=/m');
});

it('keeps payments not live and carries no fake webhook secret in .env.production.example', function () {
    $example = (string) file_get_contents(base_path('.env.production.example'));

    expect($example)->toMatch('/^PAYMENTS_LIVE=false$/m')
        ->not->toMatch('/^FAKE_GATEWAY_WEBHOOK_SECRET=\S/m');
});
