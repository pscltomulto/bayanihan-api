<?php

use App\Enums\CashOutStatus;
use App\Models\LedgerEntry;
use App\Models\Task;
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
    $s->releaseToWorker($released);

    $refunded = W::lockedTask(300);
    $s->refundPoster($refunded);

    $split = W::lockedTask(200);
    $s->splitDispute(W::dispute($split), 120);

    $user = W::user();
    W::fund($user, 1000);

    $paid = W::cashOut($user, 300);
    $s->debitCashOut($paid);
    $s->completeCashOut($paid);
    W::markCashOut($paid, CashOutStatus::Paid);

    $reversed = W::cashOut($user, 200);
    $s->debitCashOut($reversed);
    $s->reverseCashOut($reversed);
    W::markCashOut($reversed, CashOutStatus::Reversed);

    $pending = W::cashOut($user, 100);
    $s->debitCashOut($pending);

    $s->adjust($user, -50, W::admin(), 'Correction', 'adjust:d');
    $s->adjust($user, 20, W::admin(), 'Goodwill', 'adjust:e');

    W::lockedTask(150);

    return $user;
}

/**
 * Insert a raw ledger row (bypassing WalletService) and move the wallet column with it.
 */
/**
 * @param  array<string, int>  $links  task_id, cash_in_id, cash_out_id, ...
 */
function forgeRow(int $userId, string $type, string $bucket, int $amount, ?string $group = null, ?int $balanceAfter = null, bool $moveWallet = true, array $links = []): string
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
    ] + $links);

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
    W::service()->debitCashOut($cashOut);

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

// ---------------------------------------------------------------------------
// Running chain, boundary groups and per-record checks (decision 0002 addendum)
// ---------------------------------------------------------------------------

/**
 * The auditor's problems joined into one string.
 */
function auditText(): string
{
    return implode("\n", app(LedgerAuditor::class)->check());
}

it('reports a broken balance_after chain even when the latest row and the sum still match', function () {
    $user = auditedWorld();
    $rows = LedgerEntry::query()->where('wallet_user_id', $user->id)->where('bucket', 'available')->orderBy('id')->pluck('id');
    DB::table('ledger_entries')->where('id', $rows[1])->increment('balance_after', 7);

    expect(auditText())->toContain("Ledger row {$rows[1]} ")
        ->toContain('running balance')
        ->not->toContain('latest balance_after')
        ->not->toContain('ledger rows sum');
});

it('reports an extra leg hidden in a cash-in group', function () {
    $user = W::user();
    $cashIn = W::fund($user, 500);
    $group = (string) LedgerEntry::query()->where('cash_in_id', $cashIn->id)->value('group_ulid');
    forgeRow($user->id, 'refund', 'available', 5, $group);

    expect(auditText())->toContain("Ledger group {$group} is off by 5");
});

it('reports an extra fee leg hidden in a paid cash-out group', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    $group = W::service()->completeCashOut($cashOut)->groupUlid;
    W::markCashOut($cashOut, CashOutStatus::Paid);
    expect(auditText())->toBe('');

    forgeRow(W::platform()->id, 'cash_out_fee', 'available', 3, $group);

    expect(auditText())->toContain("Ledger group {$group} is off by 3");
});

it('reports a cash_in credit whose cash-in has other points', function () {
    $user = W::user();
    $cashIn = W::fund($user, 500);
    DB::table('cash_ins')->where('id', $cashIn->id)->update(['points' => 400]);

    expect(auditText())->toContain('cash_in credit with no matching paid cash-in');
});

it('reports a cash_in credit whose cash-in is not paid', function () {
    $cashIn = W::fund(W::user(), 500);
    DB::table('cash_ins')->where('id', $cashIn->id)->update(['status' => 'failed']);

    expect(auditText())->toContain('cash_in credit with no matching paid cash-in');
});

it('reports a paid cash-in credited twice', function () {
    $user = W::user();
    $cashIn = W::fund($user, 500);
    forgeRow($user->id, 'cash_in', 'available', 500, links: ['cash_in_id' => $cashIn->id]);

    expect(auditText())->toContain("Paid cash-in {$cashIn->id} has 2 credits instead of 1");
});

it('reports a paid cash-in that was never credited', function () {
    $cashIn = W::paidCashIn(W::user(), 500);

    expect(auditText())->toContain("Paid cash-in {$cashIn->id} has 0 credits instead of 1");
});

it('reports a paid cash-out with no completion group', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    W::markCashOut($cashOut, CashOutStatus::Paid);

    expect(auditText())->toContain("Paid cash-out {$cashOut->id} has 0 completion groups");
});

it('reports a paid cash-out whose net paid out differs from net_amount', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    W::service()->completeCashOut($cashOut);
    W::markCashOut($cashOut, CashOutStatus::Paid);
    DB::table('cash_outs')->where('id', $cashOut->id)->update(['net_amount' => 280, 'fee' => 20]);

    expect(auditText())->toContain("Paid cash-out {$cashOut->id} has 1 completion groups and 285 net paid out instead of 1 and 280");
});

it('reports a task whose locked net is neither 0 nor its points', function () {
    auditedWorld();
    $task = Task::query()->latest('id')->firstOrFail();
    $group = forgeRow($task->poster_id, 'refund', 'locked', -5, links: ['task_id' => $task->id]);
    forgeRow($task->poster_id, 'refund', 'available', 5, $group, links: ['task_id' => $task->id]);

    expect(auditText())->toContain("Task {$task->id} holds 145 locked points instead of 0 or 150");
});

it('reports locked rows that belong to no task', function () {
    $user = auditedWorld();
    $group = forgeRow($user->id, 'escrow_lock', 'locked', 5);
    forgeRow($user->id, 'escrow_lock', 'available', -5, $group);

    expect(auditText())->toContain('Locked rows without a task hold 5 points');
});

it('reports a cash-out whose pending net is neither 0 nor its points', function () {
    $user = W::user();
    W::fund($user, 500);
    $cashOut = W::cashOut($user, 300);
    W::service()->debitCashOut($cashOut);
    $group = forgeRow($user->id, 'cash_out', 'pending_cash_out', 5, links: ['cash_out_id' => $cashOut->id]);
    forgeRow($user->id, 'cash_out', 'available', -5, $group, links: ['cash_out_id' => $cashOut->id]);

    expect(auditText())->toContain("Cash-out {$cashOut->id} holds 305 pending points instead of 0 or 300");
});

it('uses the caller transaction as its snapshot instead of starting one', function () {
    auditedWorld();
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });
    $level = DB::transactionLevel();

    expect(app(LedgerAuditor::class)->check())->toBe([])
        ->and(DB::transactionLevel())->toBe($level)
        ->and(implode("\n", $statements))->not->toContain('START TRANSACTION');
});
