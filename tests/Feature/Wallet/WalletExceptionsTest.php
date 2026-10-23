<?php

use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use Illuminate\Support\Facades\Route;
use Tests\Support\WalletFixtures as W;

it(':dataset is a 409 domain exception with its own code', function (string $class, string $code) {
    $e = (new ReflectionClass($class))->newInstanceWithoutConstructor();

    expect($e)->toBeInstanceOf(DomainException::class)
        ->and($e->errorCode())->toBe($code)
        ->and($e->status())->toBe(409);
})->with([
    'InsufficientPoints' => [InsufficientPoints::class, 'INSUFFICIENT_POINTS'],
    'CashOutFrozen' => [CashOutFrozen::class, 'CASH_OUT_FROZEN'],
    'InvalidWalletOperation' => [InvalidWalletOperation::class, 'INVALID_WALLET_OPERATION'],
    'IdempotencyConflict' => [IdempotencyConflict::class, 'IDEMPOTENCY_CONFLICT'],
]);

it('renders a thrown InsufficientPoints on the API as a 409 error envelope', function () {
    W::boot();
    $poster = W::user();
    $task = W::task($poster, 200);

    Route::middleware('api')->post('api/v1/_test/wallet-lock', fn () => W::service()->lockForTask($task, 'lock:task:x'));

    assertErrorShape($this->postJson('api/v1/_test/wallet-lock'), 409, 'INSUFFICIENT_POINTS');
});
