<?php

use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\AlreadyVerified;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\OtpExpired;
use App\Exceptions\Domain\OtpInvalid;
use App\Exceptions\Domain\OtpLocked;
use App\Exceptions\Domain\TierTooLow;
use App\Exceptions\Domain\VerificationNotPending;
use App\Exceptions\Domain\VerificationPending;
use Illuminate\Support\Facades\Route;

it('maps each Phase 3 domain exception to its status and code', function (DomainException $e, int $status, string $code) {
    expect($e->status())->toBe($status)
        ->and($e->errorCode())->toBe($code)
        ->and($e->getMessage())->not->toBe('');
})->with([
    'otp invalid' => fn () => [new OtpInvalid(3), 422, 'OTP_INVALID'],
    'otp expired' => fn () => [new OtpExpired, 422, 'OTP_EXPIRED'],
    'otp locked' => fn () => [new OtpLocked, 429, 'OTP_LOCKED'],
    'account closed' => fn () => [new AccountClosed, 403, 'ACCOUNT_CLOSED'],
    'account suspended' => fn () => [new AccountSuspended, 403, 'ACCOUNT_SUSPENDED'],
    'tier too low' => fn () => [new TierTooLow, 403, 'TIER_TOO_LOW'],
    'verification pending' => fn () => [new VerificationPending, 409, 'VERIFICATION_PENDING'],
    'already verified' => fn () => [new AlreadyVerified, 409, 'ALREADY_VERIFIED'],
    'verification not pending' => fn () => [new VerificationNotPending, 409, 'VERIFICATION_NOT_PENDING'],
]);

it('carries attempts_left in the OtpInvalid errors payload', function () {
    expect((new OtpInvalid(3))->errors())->toBe(['attempts_left' => 3]);
});

it('has an empty errors payload by default', function () {
    expect((new CashOutFrozen)->errors())->toBe([]);
});

it('renders a domain errors payload in the API envelope', function () {
    Route::middleware('api')->get('api/v1/_test/otp-invalid', fn () => throw new OtpInvalid(2));

    $response = $this->getJson('/api/v1/_test/otp-invalid');

    assertErrorShape($response, 422, 'OTP_INVALID');
    expect($response->json('errors'))->toBe(['attempts_left' => 2]);
});

it('still renders an empty errors object for a domain exception without a payload', function () {
    Route::middleware('api')->get('api/v1/_test/closed', fn () => throw new AccountClosed);

    $response = $this->getJson('/api/v1/_test/closed');

    assertErrorShape($response, 403, 'ACCOUNT_CLOSED');
    expect($response->getContent())->toContain('"errors":{}');
});
