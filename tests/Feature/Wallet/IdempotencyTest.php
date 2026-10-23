<?php

use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\LedgerEntry;
use App\Models\Setting;
use App\Services\LedgerGroup;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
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

            return fn (WalletService $s) => $s->lockForTask($task);
        },
        'releaseToWorker' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->releaseToWorker($task);
        },
        'refundPoster' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->refundPoster($task);
        },
        'splitDispute' => function () {
            $dispute = W::dispute(W::lockedTask(200));

            return fn (WalletService $s) => $s->splitDispute($dispute, 120);
        },
        'creditCashIn' => function () {
            $cashIn = W::paidCashIn(W::user(), 500);

            return fn (WalletService $s) => $s->creditCashIn($cashIn);
        },
        'debitCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);

            return fn (WalletService $s) => $s->debitCashOut($cashOut);
        },
        'completeCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut);

            return fn (WalletService $s) => $s->completeCashOut($cashOut);
        },
        'reverseCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut);

            return fn (WalletService $s) => $s->reverseCashOut($cashOut);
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
    $first = W::service()->lockForTask($task);

    $second = W::service()->lockForTask($task);

    expect($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and(W::wallet($poster)->locked)->toBe(200);
});

it('replays a cash-in credit even when the cash-in is reloaded from the database', function () {
    $cashIn = W::paidCashIn(W::user(), 500);
    $first = W::service()->creditCashIn($cashIn);

    $second = W::service()->creditCashIn($cashIn->fresh());

    expect($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and(W::wallet($cashIn->user_id)->available)->toBe(500);
});

it('throws IdempotencyConflict and writes nothing when an adjustment reuses a lock key', function () {
    $poster = W::user();
    W::fund($poster, 1000);
    $task = W::task($poster, 200);
    W::service()->lockForTask($task);
    $before = W::state();

    expect(fn () => W::service()->adjust($poster, -100, W::admin(), 'Correction', "lock:task:{$task->id}"))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('derives one key per record, so two tasks and two cash-ins get their own groups', function () {
    $poster = W::user();
    $a = W::fund($poster, 500);
    $b = W::fund($poster, 500);
    $first = W::service()->lockForTask(W::task($poster, 200));
    $second = W::service()->lockForTask(W::task($poster, 300));

    expect($second->groupUlid)->not->toBe($first->groupUlid)
        ->and($second->replayed)->toBeFalse()
        ->and(W::keys(LedgerEntry::query()->where('cash_in_id', $a->id)->value('group_ulid')))->toBe(["cashin:{$a->id}:1"])
        ->and(W::keys(LedgerEntry::query()->where('cash_in_id', $b->id)->value('group_ulid')))->toBe(["cashin:{$b->id}:1"]);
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
    W::service()->splitDispute($dispute, 120);
    $before = W::state();

    expect(fn () => W::service()->splitDispute($dispute, 50))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict and writes nothing when an adjustment reuses a cash-in key', function () {
    $user = W::user();
    $cashIn = W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, 100, W::admin(), 'Correction', "cashin:{$cashIn->id}"))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('throws IdempotencyConflict when a key is reused by a different kind of operation', function () {
    $task = W::lockedTask(200, extraFunds: 200);
    W::service()->releaseToWorker($task);
    $user = W::user();
    W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -100, W::admin(), 'Correction', "settle:task:{$task->id}"))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('replays a split after the fee setting changed instead of conflicting', function () {
    $dispute = W::dispute(W::lockedTask(200));
    $first = W::service()->splitDispute($dispute, 120);
    $setting = Setting::query()->findOrFail('fees');
    $setting->forceFill(['value' => ['min' => 30] + $setting->value])->save();
    $before = W::state();

    $second = W::service()->splitDispute($dispute, 120);

    expect(W::fees()->splitFee(120))->toBe(30)
        ->and($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid)
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// Key format
// ---------------------------------------------------------------------------

it('lowercases a caller key, so the same key in another case replays', function () {
    $user = W::user();
    W::fund($user, 500);
    $admin = W::admin();
    $first = W::service()->adjust($user, -100, $admin, 'Correction', 'Adjust:ABC_1-x');

    $second = W::service()->adjust($user, -100, $admin, 'Correction', 'adjust:abc_1-x');

    expect(W::keys($first))->toBe(['adjust:abc_1-x:1', 'adjust:abc_1-x:2'])
        ->and($second->replayed)->toBeTrue()
        ->and($second->groupUlid)->toBe($first->groupUlid);
});

it('throws InvalidWalletOperation and writes nothing for a malformed key', function (string $key) {
    $user = W::user();
    W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -100, W::admin(), 'Correction', $key))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with([
    'empty' => '',
    'blank' => '   ',
    'space inside' => 'adjust: 1',
    'percent' => 'adjust:%',
    'non-ascii' => 'adjust:ñ',
    'too long' => str_repeat('k', 97),
]);

it('accepts a key of exactly 96 characters', function () {
    $user = W::user();
    W::fund($user, 500);

    expect(W::service()->adjust($user, -1, W::admin(), 'Correction', str_repeat('k', 96))->replayed)->toBeFalse();
});

it('compares idempotency keys byte for byte (ascii_bin)', function () {
    $collation = DB::selectOne(
        "SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ledger_entries' AND COLUMN_NAME = 'idempotency_key'",
    );

    expect($collation->charset)->toBe('ascii')
        ->and($collation->collation)->toBe('ascii_bin');
});
