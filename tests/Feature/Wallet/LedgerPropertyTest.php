<?php

use App\Enums\CashOutStatus;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\Wallet;
use App\Services\LedgerAuditor;
use App\Services\LedgerGroup;
use Illuminate\Support\Facades\DB;
use Tests\Support\WalletFixtures as W;

/*
| Property-style test: 200 random operations (valid and invalid) with a fixed
| seed across 5 users + the platform. Domain exceptions are expected outcomes.
| After every step LedgerAuditor finds nothing; at the end every wallet bucket
| equals its ledger sum and the boundary rule holds.
|
| Cash-out statuses are set by the test after a successful complete/reverse,
| standing in for CashOutService (WalletService never changes statuses).
*/

beforeEach(fn () => W::boot());

it('keeps the books balanced through 200 random wallet operations', function () {
    mt_srand(20261023);

    $s = W::service();
    $auditor = app(LedgerAuditor::class);
    $platform = W::platform();
    $admin = W::admin();
    $users = collect(range(1, 5))->map(fn () => W::user())->all();
    $pick = fn (array $items) => $items[mt_rand(0, count($items) - 1)];

    /** @var list<Task> $tasks */
    $tasks = [];
    /** @var array<int, array{model: CashOut, state: string}> $cashOuts */
    $cashOuts = [];
    /** @var list<Closure(): LedgerGroup> $done */
    $done = [];
    /** @var list<array{key: string, user: mixed, amount: int}> $adjustments */
    $adjustments = [];
    $outcomes = ['ok' => 0, 'replayed' => 0, 'domain' => 0];
    /** @var array<string, true> $succeeded */
    $succeeded = [];

    $chooseTask = function () use (&$tasks, $pick): ?Task {
        if ($tasks === []) {
            return null;
        }

        return $pick($tasks);
    };

    $chooseOpenCashOut = function () use (&$cashOuts, $pick): ?array {
        $open = array_values(array_filter($cashOuts, fn ($c) => in_array($c['state'], ['requested', 'refused'], true)));

        return $open === [] ? null : $pick($open);
    };

    $ops = [
        'cash_in' => 20, 'lock' => 22, 'release' => 14, 'refund' => 8, 'split' => 8,
        'cash_out_request' => 10, 'cash_out_complete' => 6, 'cash_out_reverse' => 4,
        'adjust' => 6, 'replay' => 8, 'conflict' => 2,
    ];
    $bag = [];
    foreach ($ops as $op => $weight) {
        array_push($bag, ...array_fill(0, $weight, $op));
    }

    for ($i = 1; $i <= 200; $i++) {
        $op = $pick($bag);
        $call = null;
        $after = null;
        $sig = null;

        switch ($op) {
            case 'cash_in':
                $cashIn = W::paidCashIn($pick($users), $pick([50, 100, 200, 500, 1000]));
                $call = fn () => $s->creditCashIn($cashIn);
                $sig = "cashin:{$cashIn->id}";
                break;

            case 'lock':
                $poster = $pick($users);
                $others = array_values(array_filter($users, fn ($u) => $u->id !== $poster->id));
                $worker = mt_rand(1, 10) === 1 ? null : $pick($others);
                $task = W::task($poster, mt_rand(50, 800), $worker);
                $tasks[] = $task;
                $call = fn () => $s->lockForTask($task);
                $sig = "lock:{$task->id}";
                break;

            case 'release':
                if ($task = $chooseTask()) {
                    $call = fn () => $s->releaseToWorker($task);
                    $sig = "release:{$task->id}";
                }
                break;

            case 'refund':
                if ($task = $chooseTask()) {
                    $call = fn () => $s->refundPoster($task);
                    $sig = "refund:{$task->id}";
                }
                break;

            case 'split':
                if ($task = $chooseTask()) {
                    $dispute = W::dispute($task);
                    $share = mt_rand(-10, $task->points + 10);
                    $call = fn () => $s->splitDispute($dispute, $share);
                    $sig = "split:{$dispute->id}:{$share}";
                }
                break;

            case 'cash_out_request':
                $owner = mt_rand(1, 20) === 1 ? $platform : $pick($users);
                $points = mt_rand(100, 600);
                $cashOut = null;
                // Row and debit in one transaction, as CashOutService::request: a refused debit leaves no row.
                $call = function () use ($s, $owner, $points, &$cashOut): LedgerGroup {
                    if ($cashOut !== null) {
                        return $s->debitCashOut($cashOut);
                    }

                    return DB::transaction(function () use ($s, $owner, $points, &$cashOut): LedgerGroup {
                        $created = W::cashOut($owner, $points, W::fees()->cashOutFee());
                        $group = $s->debitCashOut($created);
                        $cashOut = $created;

                        return $group;
                    });
                };
                $sig = "request:op{$i}";
                $after = function () use (&$cashOuts, &$cashOut) {
                    $cashOuts[$cashOut->id] = ['model' => $cashOut, 'state' => 'requested'];
                };
                break;

            case 'cash_out_complete':
                if ($entry = $chooseOpenCashOut()) {
                    $cashOut = $entry['model'];
                    $call = fn () => $s->completeCashOut($cashOut);
                    $sig = "complete:{$cashOut->id}";
                    $after = function () use (&$cashOuts, $cashOut) {
                        W::markCashOut($cashOut, CashOutStatus::Paid);
                        $cashOuts[$cashOut->id]['state'] = 'paid';
                    };
                }
                break;

            case 'cash_out_reverse':
                if ($entry = $chooseOpenCashOut()) {
                    $cashOut = $entry['model'];
                    $call = fn () => $s->reverseCashOut($cashOut);
                    $sig = "reverse:{$cashOut->id}";
                    $after = function () use (&$cashOuts, $cashOut) {
                        W::markCashOut($cashOut, CashOutStatus::Reversed);
                        $cashOuts[$cashOut->id]['state'] = 'reversed';
                    };
                }
                break;

            case 'adjust':
                $user = $pick($users);
                $amount = mt_rand(-200, 200);
                $reason = mt_rand(1, 10) === 1 ? '' : 'Property test correction';
                $key = "adjust:{$i}";
                $call = fn () => $s->adjust($user, $amount, $admin, $reason, $key);
                $sig = $key;
                $after = function () use (&$adjustments, $key, $user, $amount) {
                    $adjustments[] = ['key' => $key, 'user' => $user, 'amount' => $amount];
                };
                break;

            case 'replay':
                if ($done !== []) {
                    $before = W::state();
                    $group = $pick($done)();
                    expect($group->replayed)->toBeTrue("op #{$i}: a replay must report replayed")
                        ->and(W::state())->toBe($before, "op #{$i}: a replay must not write");
                    $outcomes['replayed']++;
                }
                break;

            case 'conflict':
                if ($adjustments !== []) {
                    $prior = $pick($adjustments);
                    $before = W::state();
                    expect(fn () => $s->adjust($prior['user'], $prior['amount'] + 1, $admin, 'Changed', $prior['key']))
                        ->toThrow(IdempotencyConflict::class)
                        ->and(W::state())->toBe($before, "op #{$i}: a conflict must not write");
                    $outcomes['domain']++;
                }
                break;
        }

        if ($call !== null) {
            try {
                $before = W::state();
                $group = $call();

                // Keys are derived per record, so repeating an operation that already
                // succeeded (e.g. releasing a released task) replays; nothing else may.
                if ($group->replayed) {
                    expect(isset($succeeded[$sig]))->toBeTrue("op #{$i} ({$op}): only a repeat of a succeeded operation may replay")
                        ->and(W::state())->toBe($before, "op #{$i} ({$op}): a replay must not write");
                    $outcomes['replayed']++;
                    $call = null;
                }
            } catch (DomainException) {
                $outcomes['domain']++;
                $call = null;
            }

            if ($call !== null) {
                $succeeded[$sig] = true;
                $done[] = $call;
                $outcomes['ok']++;
                if ($after !== null) {
                    $after();
                }
            }
        }

        expect($auditor->check())->toBe([], "LedgerAuditor found problems after op #{$i} ({$op})");
    }

    // Non-vacuous: the run exercised both paths.
    expect($outcomes['ok'])->toBeGreaterThan(60)
        ->and($outcomes['domain'])->toBeGreaterThan(10)
        ->and($outcomes['replayed'])->toBeGreaterThan(3);

    // Every wallet bucket equals its ledger sum; lifetime stats equal their ledger sums.
    foreach (Wallet::query()->get() as $wallet) {
        foreach (['available', 'locked', 'pending_cash_out'] as $bucket) {
            $sum = (int) LedgerEntry::query()->where('wallet_user_id', $wallet->user_id)->where('bucket', $bucket)->sum('amount');
            expect($wallet->{$bucket})->toBe($sum, "wallet {$wallet->user_id} {$bucket}")
                ->and($wallet->{$bucket})->toBeGreaterThanOrEqual(0);
        }

        $cashIn = (int) LedgerEntry::query()->where('wallet_user_id', $wallet->user_id)->where('type', 'cash_in')->sum('amount');
        $earned = (int) LedgerEntry::query()->where('wallet_user_id', $wallet->user_id)->where('type', 'task_payout')->sum('amount');
        expect($wallet->lifetime_cash_in)->toBe($cashIn, "wallet {$wallet->user_id} lifetime_cash_in")
            ->and($wallet->lifetime_earned)->toBe($earned, "wallet {$wallet->user_id} lifetime_earned");
    }

    // Boundary rule: all points in all wallets = paid cash-ins - net of paid cash-outs.
    $inWallets = (int) Wallet::query()->sum('available') + (int) Wallet::query()->sum('locked') + (int) Wallet::query()->sum('pending_cash_out');
    $paidIn = (int) CashIn::query()->where('status', 'paid')->sum('points');
    $paidOut = (int) CashOut::query()->where('status', 'paid')->sum('net_amount');

    expect($inWallets)->toBe($paidIn - $paidOut);
});
