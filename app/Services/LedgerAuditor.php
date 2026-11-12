<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles wallets against the ledger (plan §4 plus the decision 0002
 * addendum). Read-only; used by php artisan ledger:check and the tests.
 *
 * All reads run in one consistent snapshot: a read-only REPEATABLE READ
 * transaction started WITH CONSISTENT SNAPSHOT, or the caller's transaction
 * when there already is one.
 */
class LedgerAuditor
{
    private const CASH_IN = LedgerType::CashIn->value;

    private const CASH_OUT = LedgerType::CashOut->value;

    private const CASH_OUT_FEE = LedgerType::CashOutFee->value;

    private const LOCKED = LedgerBucket::Locked->value;

    private const PENDING = LedgerBucket::PendingCashOut->value;

    private const AVAILABLE = LedgerBucket::Available->value;

    private const PAID_IN = CashInStatus::Paid->value;

    private const PAID_OUT = CashOutStatus::Paid->value;

    /**
     * Every problem found, as a human-readable line; empty when the books are clean.
     *
     * @return list<string>
     */
    public function check(): array
    {
        if (DB::transactionLevel() > 0) {
            return $this->problems();
        }

        DB::unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

        try {
            return $this->problems();
        } finally {
            DB::unprepared('COMMIT');
        }
    }

    /**
     * @return list<string>
     */
    private function problems(): array
    {
        return [
            ...$this->walletProblems(),
            ...$this->chainProblems(),
            ...$this->groupProblems(),
            ...$this->cashInProblems(),
            ...$this->cashOutProblems(),
            ...$this->escrowProblems(),
            ...$this->boundaryProblems(),
        ];
    }

    /**
     * Every bucket equals the sum of its ledger rows, and the latest
     * balance_after equals the wallet column.
     *
     * @return list<string>
     */
    private function walletProblems(): array
    {
        $buckets = array_map(fn (LedgerBucket $bucket) => $bucket->value, LedgerBucket::cases());
        $sums = $this->byWalletAndBucket(
            DB::table('ledger_entries')->select('wallet_user_id', 'bucket', DB::raw('SUM(amount) AS value'))->groupBy('wallet_user_id', 'bucket')->get(),
        );
        $latest = $this->byWalletAndBucket(
            DB::table('ledger_entries AS le')
                ->joinSub(
                    DB::table('ledger_entries')->select(DB::raw('MAX(id) AS id'))->groupBy('wallet_user_id', 'bucket'),
                    'last',
                    'last.id',
                    '=',
                    'le.id',
                )
                ->get(['le.wallet_user_id', 'le.bucket', 'le.balance_after AS value']),
        );

        $problems = [];

        foreach (DB::table('wallets')->orderBy('user_id')->get(['user_id', ...$buckets]) as $wallet) {
            foreach ($buckets as $bucket) {
                $balance = (int) $wallet->{$bucket};
                $sum = $sums[$wallet->user_id][$bucket] ?? 0;

                if ($balance !== $sum) {
                    $problems[] = "Wallet {$wallet->user_id} {$bucket} is {$balance} but its ledger rows sum to {$sum}.";
                }

                if (isset($latest[$wallet->user_id][$bucket]) && $latest[$wallet->user_id][$bucket] !== $balance) {
                    $problems[] = "Wallet {$wallet->user_id} {$bucket} is {$balance} but its latest balance_after is {$latest[$wallet->user_id][$bucket]}.";
                }
            }
        }

        return $problems;
    }

    /**
     * Per wallet and bucket, in id order: balance_after = previous balance_after + amount
     * (the first row's balance_after = its amount).
     *
     * @return list<string>
     */
    private function chainProblems(): array
    {
        $rows = DB::select(
            'SELECT id, wallet_user_id, bucket, balance_after, expected FROM (
                SELECT id, wallet_user_id, bucket, balance_after,
                       CAST(COALESCE(LAG(balance_after) OVER (PARTITION BY wallet_user_id, bucket ORDER BY id), 0) AS SIGNED) + amount AS expected
                FROM ledger_entries
             ) chain WHERE balance_after <> expected ORDER BY id',
        );

        return array_map(
            fn (object $row) => "Ledger row {$row->id} (wallet {$row->wallet_user_id} {$row->bucket}) has balance_after {$row->balance_after} but the running balance is {$row->expected}.",
            $rows,
        );
    }

    /**
     * Every group sums to zero once the boundary legs are taken out: cash_in
     * credits and the net of a paid cash-out leaving pending_cash_out.
     *
     * @return list<string>
     */
    private function groupProblems(): array
    {
        $rows = DB::select(
            'SELECT group_ulid, SUM(amount)
                    - SUM(CASE WHEN type = ? THEN amount ELSE 0 END)
                    - SUM(CASE WHEN type = ? AND bucket = ? AND amount < 0 THEN amount ELSE 0 END) AS rest
             FROM ledger_entries GROUP BY group_ulid HAVING rest <> 0 ORDER BY group_ulid',
            [self::CASH_IN, self::CASH_OUT, self::PENDING],
        );

        return array_map(fn (object $row) => "Ledger group {$row->group_ulid} is off by {$row->rest} after its boundary legs.", $rows);
    }

    /**
     * Each cash_in row matches a paid cash-in (same user and points), and each
     * paid cash-in is credited exactly once.
     *
     * @return list<string>
     */
    private function cashInProblems(): array
    {
        $problems = [];

        $unmatched = DB::select(
            'SELECT le.id FROM ledger_entries le LEFT JOIN cash_ins ci ON ci.id = le.cash_in_id
             WHERE le.type = ? AND (ci.id IS NULL OR ci.status <> ? OR ci.points <> le.amount OR ci.user_id <> le.wallet_user_id OR le.bucket <> ?)
             ORDER BY le.id',
            [self::CASH_IN, self::PAID_IN, self::AVAILABLE],
        );

        foreach ($unmatched as $row) {
            $problems[] = "Ledger row {$row->id} is a cash_in credit with no matching paid cash-in.";
        }

        $credits = DB::select(
            'SELECT ci.id, COUNT(le.id) AS credits FROM cash_ins ci
             LEFT JOIN ledger_entries le ON le.cash_in_id = ci.id AND le.type = ?
             WHERE ci.status = ? GROUP BY ci.id HAVING credits <> 1 ORDER BY ci.id',
            [self::CASH_IN, self::PAID_IN],
        );

        foreach ($credits as $row) {
            $problems[] = "Paid cash-in {$row->id} has {$row->credits} credits instead of 1.";
        }

        return $problems;
    }

    /**
     * Each paid cash-out has exactly one completion group, whose net leaving
     * pending_cash_out equals net_amount; each cash-out's pending net is 0 or its points.
     *
     * @return list<string>
     */
    private function cashOutProblems(): array
    {
        $problems = [];

        $completions = DB::select(
            'SELECT co.id, co.net_amount,
                    COUNT(DISTINCT le.group_ulid) AS completions,
                    -COALESCE(SUM(CASE WHEN le.type = ? THEN le.amount END), 0) AS net_left
             FROM cash_outs co
             LEFT JOIN ledger_entries le ON le.cash_out_id = co.id AND le.bucket = ? AND le.amount < 0 AND le.type IN (?, ?)
             WHERE co.status = ?
             GROUP BY co.id, co.net_amount
             HAVING completions <> 1 OR net_left <> co.net_amount
             ORDER BY co.id',
            [self::CASH_OUT, self::PENDING, self::CASH_OUT, self::CASH_OUT_FEE, self::PAID_OUT],
        );

        foreach ($completions as $row) {
            $problems[] = "Paid cash-out {$row->id} has {$row->completions} completion groups and {$row->net_left} net paid out instead of 1 and {$row->net_amount}.";
        }

        $pending = DB::select(
            'SELECT le.cash_out_id, co.points, SUM(le.amount) AS net FROM ledger_entries le
             LEFT JOIN cash_outs co ON co.id = le.cash_out_id
             WHERE le.bucket = ?
             GROUP BY le.cash_out_id, co.points
             HAVING le.cash_out_id IS NULL OR (net <> 0 AND net <> co.points)
             ORDER BY le.cash_out_id',
            [self::PENDING],
        );

        foreach ($pending as $row) {
            $problems[] = $row->cash_out_id === null
                ? "pending_cash_out rows without a cash-out hold {$row->net} points."
                : "Cash-out {$row->cash_out_id} holds {$row->net} pending points instead of 0 or {$row->points}.";
        }

        return [...$problems, ...$this->cashOutStatusProblems()];
    }

    /**
     * A cash-out's status matches its ledger: open (requested, held, processing,
     * failed) ⇒ pending net = points and no settlement; reversed ⇒ pending net 0
     * with one reversal group; paid ⇒ pending net 0 with one completion group.
     *
     * @return list<string>
     */
    private function cashOutStatusProblems(): array
    {
        $open = [CashOutStatus::Requested->value, CashOutStatus::Held->value, CashOutStatus::Processing->value, CashOutStatus::Failed->value];
        $openList = implode(', ', array_fill(0, count($open), '?'));

        $rows = DB::select(
            "SELECT id, status, points, net, completions, reversals,
                    CASE WHEN status IN ({$openList}) THEN points ELSE 0 END AS expected_net,
                    CASE WHEN status = ? THEN 1 ELSE 0 END AS expected_completions,
                    CASE WHEN status = ? THEN 1 ELSE 0 END AS expected_reversals
             FROM (
                SELECT co.id, co.status, co.points,
                       CAST(COALESCE(SUM(CASE WHEN le.bucket = ? THEN le.amount END), 0) AS SIGNED) AS net,
                       COUNT(DISTINCT CASE WHEN le.bucket = ? AND le.amount < 0 AND le.type IN (?, ?) THEN le.group_ulid END) AS completions,
                       COUNT(DISTINCT CASE WHEN le.bucket = ? AND le.amount < 0 AND le.type = ? THEN le.group_ulid END) AS reversals
                FROM cash_outs co
                LEFT JOIN ledger_entries le ON le.cash_out_id = co.id
                GROUP BY co.id, co.status, co.points
             ) state
             HAVING net <> expected_net OR completions <> expected_completions OR reversals <> expected_reversals
             ORDER BY id",
            [
                ...$open,
                self::PAID_OUT,
                CashOutStatus::Reversed->value,
                self::PENDING,
                self::PENDING, self::CASH_OUT, self::CASH_OUT_FEE,
                self::PENDING, LedgerType::CashOutReversal->value,
            ],
        );

        return array_map(
            fn (object $row) => "Cash-out {$row->id} is {$row->status} but holds {$row->net} pending points with {$row->completions} completion and {$row->reversals} reversal groups (expected {$row->expected_net}, {$row->expected_completions} and {$row->expected_reversals}).",
            $rows,
        );
    }

    /**
     * Each task's locked net is 0 or its points.
     *
     * @return list<string>
     */
    private function escrowProblems(): array
    {
        $rows = DB::select(
            'SELECT le.task_id, t.points, SUM(le.amount) AS net FROM ledger_entries le
             LEFT JOIN tasks t ON t.id = le.task_id
             WHERE le.bucket = ?
             GROUP BY le.task_id, t.points
             HAVING le.task_id IS NULL OR (net <> 0 AND net <> t.points)
             ORDER BY le.task_id',
            [self::LOCKED],
        );

        return array_map(fn (object $row) => $row->task_id === null
            ? "Locked rows without a task hold {$row->net} points."
            : "Task {$row->task_id} holds {$row->net} locked points instead of 0 or {$row->points}.", $rows);
    }

    /**
     * Points in all wallets = paid cash-ins - net of paid cash-outs.
     *
     * @return list<string>
     */
    private function boundaryProblems(): array
    {
        $total = (int) DB::table('wallets')->sum(DB::raw('available + locked + pending_cash_out'));
        $paidIn = (int) DB::table('cash_ins')->where('status', self::PAID_IN)->sum('points');
        $paidOut = (int) DB::table('cash_outs')->where('status', self::PAID_OUT)->sum('net_amount');

        if ($total === $paidIn - $paidOut) {
            return [];
        }

        return ["All wallets hold {$total} points but paid cash-ins ({$paidIn}) minus paid cash-outs ({$paidOut}) is ".($paidIn - $paidOut).'.'];
    }

    /**
     * @param  iterable<object>  $rows  rows with wallet_user_id, bucket and value
     * @return array<int, array<string, int>>
     */
    private function byWalletAndBucket(iterable $rows): array
    {
        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->wallet_user_id][(string) $row->bucket] = (int) $row->value;
        }

        return $map;
    }
}
