<?php

use App\Exceptions\Domain\IdempotencyConflict;
use App\Services\LedgerGroup;
use App\Services\WalletService;
use Tests\Support\WalletFixtures as W;

/*
| Golden rule 4: the same call with the same key is a no-op that returns the
| original group (replayed = true); the same key with different amounts or
| wallets throws IdempotencyConflict and writes nothing.
*/

beforeEach(fn () => W::boot());

/**
 * Each case prepares the world and returns a closure that performs one wallet call.
 *
 * @return array<string, Closure(): Closure(WalletService): LedgerGroup>
 */
function idempotentCalls(): array
{
    return [
        'lockForTask' => function () {
            $poster = W::user();
            W::fund($poster, 500);
            $task = W::task($poster, 200);

            return fn (WalletService $s) => $s->lockForTask($task, 'k:lock');
        },
        'releaseToWorker' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->releaseToWorker($task, 'k:release');
        },
        'refundPoster' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->refundPoster($task, 'k:refund');
        },
        'splitDispute' => function () {
            $dispute = W::dispute(W::lockedTask(200));

            return fn (WalletService $s) => $s->splitDispute($dispute, 120, 'k:split');
        },
        'creditCashIn' => function () {
            $cashIn = W::paidCashIn(W::user(), 500);

            return fn (WalletService $s) => $s->creditCashIn($cashIn, 'k:cashin');
        },
        'debitCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);

            return fn (WalletService $s) => $s->debitCashOut($cashOut, 'k:request');
        },
        'completeCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut, 'k:request');

            return fn (WalletService $s) => $s->completeCashOut($cashOut, 'k:paid');
        },
        'reverseCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut, 'k:request');

            return fn (WalletService $s) => $s->reverseCashOut($cashOut, 'k:reverse');
        },
        'adjust' => function () {
            $user = W::user();
            W::fund($user, 500);
            $admin = W::admin();

            return fn (WalletService $s) => $s->adjust($user, -100, $admin, 'Correction', 'k:adjust');
        },
    ];
}

it('replays :dataset with the same key: same group, replayed = true, nothing new written', function (string $method) {
    $call = idempotentCalls()[$method]();

    $first = $call(W::service());
    $afterFirst = W::state();
    $second = $call(W::service());

    expect($first->replayed)->toBeFalse()
        ->and($second)->toBeInstanceOf(LedgerGroup::class)
        ->and($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and($second->entries->pluck('id')->all())->toBe($first->entries->pluck('id')->all())
        ->and(W::state())->toBe($afterFirst);
})->with(array_keys(idempotentCalls()));

it('replays a lock even after the poster spent the rest of the balance', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);
    $first = W::service()->lockForTask($task, 'k:lock');

    $second = W::service()->lockForTask($task, 'k:lock');

    expect($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and(W::wallet($poster)->locked)->toBe(200);
});

it('replays a cash-in credit even when the cash-in is reloaded from the database', function () {
    $cashIn = W::paidCashIn(W::user(), 500);
    $first = W::service()->creditCashIn($cashIn, 'k:cashin');

    $second = W::service()->creditCashIn($cashIn->fresh(), 'k:cashin');

    expect($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and(W::wallet($cashIn->user_id)->available)->toBe(500);
});

it('throws IdempotencyConflict and writes nothing when a lock key is reused for another task', function () {
    $poster = W::user();
    W::fund($poster, 1000);
    W::service()->lockForTask(W::task($poster, 200), 'k:lock');
    $other = W::task($poster, 300);
    $before = W::state();

    expect(fn () => W::service()->lockForTask($other, 'k:lock'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict and writes nothing when an adjustment key is reused with another amount', function () {
    $user = W::user();
    W::fund($user, 500);
    $admin = W::admin();
    W::service()->adjust($user, -100, $admin, 'Correction', 'k:adjust');
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -150, $admin, 'Correction', 'k:adjust'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict and writes nothing when an adjustment key is reused for another user', function () {
    $user = W::user();
    $other = W::user();
    W::fund($user, 500);
    W::fund($other, 500);
    $admin = W::admin();
    W::service()->adjust($user, -100, $admin, 'Correction', 'k:adjust');
    $before = W::state();

    expect(fn () => W::service()->adjust($other, -100, $admin, 'Correction', 'k:adjust'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict and writes nothing when a split key is reused with another share', function () {
    $dispute = W::dispute(W::lockedTask(200, extraFunds: 200));
    W::service()->splitDispute($dispute, 120, 'k:split');
    $before = W::state();

    expect(fn () => W::service()->splitDispute($dispute, 50, 'k:split'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict and writes nothing when a cash-in key is reused for another cash-in', function () {
    $user = W::user();
    W::service()->creditCashIn(W::paidCashIn($user, 500), 'k:cashin');
    $other = W::paidCashIn($user, 100);
    $before = W::state();

    expect(fn () => W::service()->creditCashIn($other, 'k:cashin'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict when a key is reused by a different kind of operation', function () {
    $task = W::lockedTask(200, extraFunds: 200);
    W::service()->releaseToWorker($task, 'k:shared');
    $user = W::user();
    W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -100, W::admin(), 'Correction', 'k:shared'))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});
