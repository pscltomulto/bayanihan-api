<?php

use App\Enums\CashOutStatus;
use App\Models\User;
use App\Services\LedgerAuditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\WalletFixtures as W;

/*
| LedgerAuditor::check(): list<string> of problems, empty when the books are clean.
| The four checks (plan §4):
|  1. every wallet bucket == SUM(ledger amounts) for that wallet + bucket;
|  2. the latest balance_after per wallet + bucket == the wallet column;
|  3. every group sums to zero, except cash_in groups and paid cash-out groups;
|  4. SUM(all wallet buckets) == SUM(paid cash_ins.points) - SUM(paid cash_outs.net_amount).
| Tampering below writes the tables directly on purpose (it simulates a bug or an attack).
*/

beforeEach(fn () => W::boot());

/**
 * A world that touched every WalletService method once; returns a funded user.
 */
function auditedWorld(): User
{
    $s = W::service();

    $released = W::lockedTask(200);
    $s->releaseToWorker($released, 'release:a');

    $refunded = W::lockedTask(300);
    $s->refundPoster($refunded, 'refund:b');

    $split = W::lockedTask(200);
    $s->splitDispute(W::dispute($split), 120, 'split:c');

    $user = W::user();
    W::fund($user, 1000);

    $paid = W::cashOut($user, 300);
    $s->debitCashOut($paid, 'cashout:p:request');
    $s->completeCashOut($paid, 'cashout:p:paid');
    W::markCashOut($paid, CashOutStatus::Paid);

    $reversed = W::cashOut($user, 200);
    $s->debitCashOut($reversed, 'cashout:r:request');
    $s->reverseCashOut($reversed, 'cashout:r:reverse');
    W::markCashOut($reversed, CashOutStatus::Reversed);

    $pending = W::cashOut($user, 100);
    $s->debitCashOut($pending, 'cashout:q:request');

    $s->adjust($user, -50, W::admin(), 'Correction', 'adjust:d');
    $s->adjust($user, 20, W::admin(), 'Goodwill', 'adjust:e');

    return $user;
}

/**
 * Insert a raw ledger row (bypassing WalletService) and move the wallet column with it.
 */
function forgeRow(int $userId, string $type, string $bucket, int $amount, ?string $group = null, ?int $balanceAfter = null, bool $moveWallet = true): string
{
    $group ??= (string) Str::ulid();
    $current = (int) DB::table('wallets')->where('user_id', $userId)->value($bucket);

    DB::table('ledger_entries')->insert([
        'group_ulid' => $group,
        'wallet_user_id' => $userId,
        'type' => $type,
        'bucket' => $bucket,
        'amount' => $amount,
        'balance_after' => $balanceAfter ?? $current + $amount,
        'idempotency_key' => 'forged:'.Str::random(12),
        'created_at' => now(),
    ]);

    if ($moveWallet) {
        DB::table('wallets')->where('user_id', $userId)->update([$bucket => $current + $amount]);
    }

    return $group;
}

it('reports no problems after every WalletService method has run', function () {
    auditedWorld();

    expect(app(LedgerAuditor::class)->check())->toBe([]);
});

it('reports no problems on an empty ledger', function () {
    expect(app(LedgerAuditor::class)->check())->toBe([]);
});

it('reports a wallet bucket that no longer matches its ledger sum', function () {
    $user = auditedWorld();
    DB::table('wallets')->where('user_id', $user->id)->increment('available', 5);

    expect(app(LedgerAuditor::class)->check())->not->toBe([]);
});

it('reports a latest balance_after that does not match the wallet column', function () {
    $user = auditedWorld();
    $group = (string) Str::ulid();
    forgeRow($user->id, 'adjustment', 'available', 5, $group, balanceAfter: 999, moveWallet: false);
    forgeRow($user->id, 'adjustment', 'available', -5, $group, balanceAfter: 999, moveWallet: false);

    expect(app(LedgerAuditor::class)->check())->not->toBe([]);
});

it('reports a non-boundary group that does not sum to zero, naming the group', function () {
    $user = auditedWorld();
    $group = forgeRow($user->id, 'refund', 'available', 5);

    $problems = app(LedgerAuditor::class)->check();

    expect($problems)->not->toBe([])
        ->and(implode("\n", $problems))->toContain($group);
});

it('reports a cash_in credit that has no paid cash-in behind it (boundary rule)', function () {
    $user = auditedWorld();
    forgeRow($user->id, 'cash_in', 'available', 5);

    expect(app(LedgerAuditor::class)->check())->not->toBe([]);
});

it('reports a paid cash-in that was never credited (boundary rule)', function () {
    auditedWorld();
    W::paidCashIn(W::user(), 500);

    expect(app(LedgerAuditor::class)->check())->not->toBe([]);
});

it('does not count requested or reversed cash-outs as money that left', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut, 'cashout:x:request');

    expect(app(LedgerAuditor::class)->check())->toBe([]);
});

// ---------------------------------------------------------------------------
// php artisan ledger:check
// ---------------------------------------------------------------------------

it('exits 0 from ledger:check when the books are clean', function () {
    auditedWorld();

    $this->artisan('ledger:check')->assertExitCode(0);
});

it('exits 1 from ledger:check and lists the problems when a wallet was tampered', function () {
    $user = auditedWorld();
    DB::table('wallets')->where('user_id', $user->id)->increment('available', 5);
    $problems = app(LedgerAuditor::class)->check();

    $command = $this->artisan('ledger:check');
    foreach ($problems as $problem) {
        $command->expectsOutputToContain($problem);
    }
    $command->assertExitCode(1);
});
