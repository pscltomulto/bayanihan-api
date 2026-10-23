<?php

use App\Enums\CashInStatus;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\WalletFixtures as W;

/*
| creditCashIn, debitCashOut, completeCashOut, reverseCashOut (plan §2).
| Cash-in and a paid cash-out are boundary events: their groups do not sum to zero.
*/

beforeEach(fn () => W::boot());

// ---------------------------------------------------------------------------
// creditCashIn
// ---------------------------------------------------------------------------

it('credits a cash-in to the user available and lifetime_cash_in', function () {
    $user = W::user();
    $cashIn = W::paidCashIn($user, 500);

    $group = W::service()->creditCashIn($cashIn);

    expect(W::legs($group))->toBe([['cash_in', $user->id, 'available', 500, 500]])
        ->and(W::wallet($user)->available)->toBe(500)
        ->and(W::wallet($user)->lifetime_cash_in)->toBe(500)
        ->and(W::groupSum($group))->toBe(500);
});

it('links the cash-in row, keys it cashin:{id}:1 and bumps the version once', function () {
    $user = W::user();
    $cashIn = W::paidCashIn($user, 500);
    $before = W::wallet($user)->version;

    $group = W::service()->creditCashIn($cashIn);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('cash_in_id')->all())->toBe([$cashIn->id])
        ->and(W::keys($group))->toBe(["cashin:{$cashIn->id}:1"])
        ->and(W::wallet($user)->version)->toBe($before + 1);
});

it('adds to an existing balance and sets balance_after to the new total', function () {
    $user = W::user();
    W::fund($user, 100);

    $group = W::service()->creditCashIn(W::paidCashIn($user, 50));

    expect(W::legs($group))->toBe([['cash_in', $user->id, 'available', 50, 150]])
        ->and(W::wallet($user)->lifetime_cash_in)->toBe(150);
});

// ---------------------------------------------------------------------------
// debitCashOut (request)
// ---------------------------------------------------------------------------

it('moves the requested points from available to pending_cash_out', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);

    $group = W::service()->debitCashOut($cashOut);

    expect(W::legs($group))->toBe([
        ['cash_out', $user->id, 'available', -300, 200],
        ['cash_out', $user->id, 'pending_cash_out', 300, 300],
    ])
        ->and(W::groupSum($group))->toBe(0)
        ->and(W::wallet($user)->available)->toBe(200)
        ->and(W::wallet($user)->pending_cash_out)->toBe(300);
});

it('links the request rows to the cash-out and bumps the version once', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    $before = W::wallet($user)->version;

    $group = W::service()->debitCashOut($cashOut);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('cash_out_id')->unique()->all())->toBe([$cashOut->id])
        ->and(W::keys($group))->toBe(["cashout:{$cashOut->id}:request:1", "cashout:{$cashOut->id}:request:2"])
        ->and(W::wallet($user)->version)->toBe($before + 1);
});

it('throws InsufficientPoints and writes nothing when available is below the cash-out points', function () {
    $user = W::user();
    W::fund($user, 299);
    $cashOut = W::cashOut($user, 300);
    $before = W::state();

    expect(fn () => W::service()->debitCashOut($cashOut))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

it('throws CashOutFrozen and writes nothing when the wallet is cash-out frozen', function () {
    $user = W::user();
    W::fund($user, 500);
    W::freezeCashOut($user);
    $cashOut = W::cashOut($user, 300);
    $before = W::state();

    expect(fn () => W::service()->debitCashOut($cashOut))->toThrow(CashOutFrozen::class)
        ->and(W::state())->toBe($before);
});

it('refuses a cash-out from the platform wallet because it is always frozen', function () {
    $platform = W::platform();
    $cashOut = W::cashOut($platform, 100);

    expect(fn () => W::service()->debitCashOut($cashOut))->toThrow(CashOutFrozen::class);
});

// ---------------------------------------------------------------------------
// completeCashOut (paid)
// ---------------------------------------------------------------------------

it('completes a paid cash-out: net and fee leave pending, the fee goes to the platform', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300, 15);
    W::service()->debitCashOut($cashOut);
    $platform = W::platform();

    $group = W::service()->completeCashOut($cashOut);

    expect(W::legs($group))->toBe([
        ['cash_out', $user->id, 'pending_cash_out', -285, 15],
        ['cash_out_fee', $user->id, 'pending_cash_out', -15, 0],
        ['cash_out_fee', $platform->id, 'available', 15, 15],
    ])
        ->and(W::groupSum($group))->toBe(-285)
        ->and(W::wallet($user)->pending_cash_out)->toBe(0)
        ->and(W::wallet($user)->available)->toBe(200)
        ->and(W::wallet($platform)->available)->toBe(15);
});

it('links the paid rows to the cash-out and bumps user and platform versions once each', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    $platform = W::platform();
    $before = W::snapshot();

    $group = W::service()->completeCashOut($cashOut);
    $after = W::snapshot();

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('cash_out_id')->unique()->all())->toBe([$cashOut->id])
        ->and(W::keys($group))->toBe(["settle:cashout:{$cashOut->id}:1", "settle:cashout:{$cashOut->id}:2", "settle:cashout:{$cashOut->id}:3"])
        ->and($after[$user->id]['version'])->toBe($before[$user->id]['version'] + 1)
        ->and($after[$platform->id]['version'])->toBe($before[$platform->id]['version'] + 1);
});

it('throws InvalidWalletOperation and writes nothing when completing a cash-out that was never debited', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    $before = W::state();

    expect(fn () => W::service()->completeCashOut($cashOut))->toThrow(InvalidWalletOperation::class, 'no matching pending')
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// reverseCashOut (payout failed)
// ---------------------------------------------------------------------------

it('reverses a failed cash-out: pending -300, available +300', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);

    $group = W::service()->reverseCashOut($cashOut);

    expect(W::legs($group))->toBe([
        ['cash_out_reversal', $user->id, 'pending_cash_out', -300, 0],
        ['cash_out_reversal', $user->id, 'available', 300, 500],
    ])
        ->and(W::groupSum($group))->toBe(0)
        ->and(W::wallet($user)->available)->toBe(500)
        ->and(W::wallet($user)->pending_cash_out)->toBe(0);
});

it('links the reversal rows to the cash-out and bumps the version once', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    $before = W::wallet($user)->version;

    $group = W::service()->reverseCashOut($cashOut);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('cash_out_id')->unique()->all())->toBe([$cashOut->id])
        ->and(W::keys($group))->toBe(["settle:cashout:{$cashOut->id}:1", "settle:cashout:{$cashOut->id}:2"])
        ->and(W::wallet($user)->version)->toBe($before + 1);
});

it('reverses even when the wallet is cash-out frozen', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    W::freezeCashOut($user);

    W::service()->reverseCashOut($cashOut);

    expect(W::wallet($user)->available)->toBe(500);
});

it('throws InvalidWalletOperation and writes nothing when reversing a cash-out that was never debited', function () {
    $user = W::user();
    $cashOut = W::cashOut($user, 300);
    $before = W::state();

    expect(fn () => W::service()->reverseCashOut($cashOut))->toThrow(InvalidWalletOperation::class, 'no matching pending')
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// Per-record checks (decision 0002 addendum)
// ---------------------------------------------------------------------------

it('throws InvalidWalletOperation and writes nothing when crediting a cash-in that is not paid', function (string $status) {
    $cashIn = W::paidCashIn(W::user(), 500);
    DB::table('cash_ins')->where('id', $cashIn->id)->update(['status' => $status]);
    $before = W::state();

    expect(fn () => W::service()->creditCashIn($cashIn))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with([CashInStatus::Pending->value, CashInStatus::Failed->value, CashInStatus::Expired->value]);

it('throws InvalidWalletOperation when crediting a cash-in of 0 points', function () {
    $cashIn = W::paidCashIn(W::user(), 0);

    expect(fn () => W::service()->creditCashIn($cashIn))->toThrow(InvalidWalletOperation::class);
});

it('credits the cash-in points stored in the database, not the instance passed in', function () {
    $cashIn = W::paidCashIn(W::user(), 500);
    $cashIn->points = 50000;

    $group = W::service()->creditCashIn($cashIn);

    expect(W::legs($group)[0][3])->toBe(500);
});

it('throws InvalidWalletOperation for a cash-out whose numbers do not add up', function (int $points, int $fee, int $net) {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    DB::table('cash_outs')->where('id', $cashOut->id)->update(['points' => $points, 'fee' => $fee, 'net_amount' => $net]);
    $before = W::state();

    expect(fn () => W::service()->debitCashOut($cashOut))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with(['net + fee above points' => [300, 15, 300], 'net + fee below points' => [300, 15, 200], 'zero points' => [0, 0, 0]]);

it('debits the cash-out points stored in the database, not the instance passed in', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    $cashOut->points = 10;

    expect(W::legs(W::service()->debitCashOut($cashOut))[0][3])->toBe(-300);
});

it('replays a repeated request, also after the cash-out was reversed', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    $first = W::service()->debitCashOut($cashOut);
    W::service()->reverseCashOut($cashOut);
    $before = W::state();

    expect(W::service()->debitCashOut($cashOut)->groupUlid)->toBe($first->groupUlid)
        ->and(W::state())->toBe($before);
});

it('settles a cash-out once: complete and reverse share one key', function (string $first, string $second) {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    W::service()->{$first}($cashOut);
    $before = W::state();

    expect(W::service()->{$first}($cashOut)->replayed)->toBeTrue()
        ->and(fn () => W::service()->{$second}($cashOut))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
})->with([['completeCashOut', 'reverseCashOut'], ['reverseCashOut', 'completeCashOut']]);

it('never completes a cash-out from another cash-out\'s pending points', function () {
    $user = W::user();
    W::fund($user, 500);
    W::service()->debitCashOut(W::cashOut($user, 300));
    $other = W::cashOut($user, 100);
    $before = W::state();

    expect(fn () => W::service()->completeCashOut($other))->toThrow(InvalidWalletOperation::class, 'no matching pending')
        ->and(fn () => W::service()->reverseCashOut($other))->toThrow(InvalidWalletOperation::class, 'no matching pending')
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation when a request finds the cash-out already holding pending points', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    // Simulate a debit written without the request key (a bug or tampering).
    $group = (string) Str::ulid();
    foreach ([['available', -300, 200], ['pending_cash_out', 300, 300]] as $n => [$bucket, $amount, $after]) {
        DB::table('ledger_entries')->insert([
            'group_ulid' => $group, 'wallet_user_id' => $user->id, 'type' => 'cash_out', 'bucket' => $bucket,
            'amount' => $amount, 'balance_after' => $after, 'cash_out_id' => $cashOut->id, 'idempotency_key' => "forged:{$cashOut->id}:{$n}",
            'created_at' => now(),
        ]);
    }

    expect(fn () => W::service()->debitCashOut($cashOut))->toThrow(InvalidWalletOperation::class, 'already debited');
});
