<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles wallets against the ledger (plan §4). Read-only; used by
 * php artisan ledger:check and the tests.
 */
class LedgerAuditor
{
    /**
     * Every problem found, as a human-readable line; empty when the books are clean.
     *
     * @return list<string>
     */
    public function check(): array
    {
        $buckets = array_map(fn (LedgerBucket $bucket) => $bucket->value, LedgerBucket::cases());
        $wallets = DB::table('wallets')->orderBy('user_id')->get(['user_id', ...$buckets]);
        $sums = $this->byWalletAndBucket(
            DB::table('ledger_entries')->select('wallet_user_id', 'bucket', DB::raw('SUM(amount) AS value'))->groupBy('wallet_user_id', 'bucket')->get(),
        );
        $latest = $this->byWalletAndBucket(
            DB::table('ledger_entries AS le')
                ->joinSub(
                    DB::table('ledger_entries')->select('wallet_user_id', 'bucket', DB::raw('MAX(id) AS id'))->groupBy('wallet_user_id', 'bucket'),
                    'last',
                    'last.id',
                    '=',
                    'le.id',
                )
                ->get(['le.wallet_user_id', 'le.bucket', 'le.balance_after AS value']),
        );

        $problems = [];
        $total = 0;

        foreach ($wallets as $wallet) {
            foreach ($buckets as $bucket) {
                $balance = (int) $wallet->{$bucket};
                $total += $balance;
                $sum = $sums[$wallet->user_id][$bucket] ?? 0;

                // 1. Every bucket equals the sum of its ledger rows.
                if ($balance !== $sum) {
                    $problems[] = "Wallet {$wallet->user_id} {$bucket} is {$balance} but its ledger rows sum to {$sum}.";
                }

                // 2. The latest balance_after equals the wallet column.
                if (isset($latest[$wallet->user_id][$bucket]) && $latest[$wallet->user_id][$bucket] !== $balance) {
                    $problems[] = "Wallet {$wallet->user_id} {$bucket} is {$balance} but its latest balance_after is {$latest[$wallet->user_id][$bucket]}.";
                }
            }
        }

        // 3. Every group sums to zero, except the boundary events: a cash-in, and a
        //    paid cash-out (net leaving pending_cash_out as a cash_out row).
        $unbalanced = DB::table('ledger_entries')
            ->select('group_ulid', DB::raw('SUM(amount) AS total'))
            ->groupBy('group_ulid')
            ->havingRaw('SUM(amount) <> 0')
            ->havingRaw('SUM(type = ?) = 0', [LedgerType::CashIn->value])
            ->havingRaw('SUM(type = ? AND bucket = ? AND amount < 0) = 0', [LedgerType::CashOut->value, LedgerBucket::PendingCashOut->value])
            ->orderBy('group_ulid')
            ->get();

        foreach ($unbalanced as $group) {
            $problems[] = "Ledger group {$group->group_ulid} sums to {$group->total}, not 0.";
        }

        // 4. Boundary rule: points in all wallets = paid cash-ins - net of paid cash-outs.
        $paidIn = (int) DB::table('cash_ins')->where('status', CashInStatus::Paid->value)->sum('points');
        $paidOut = (int) DB::table('cash_outs')->where('status', CashOutStatus::Paid->value)->sum('net_amount');

        if ($total !== $paidIn - $paidOut) {
            $problems[] = "All wallets hold {$total} points but paid cash-ins ({$paidIn}) minus paid cash-outs ({$paidOut}) is ".($paidIn - $paidOut).'.';
        }

        return $problems;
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
