<?php

namespace App\Queries;

use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The user's own ledger, one item per group with a leg on their wallet, newest
 * first by group_ulid. Only this wallet's legs are read, so other wallets
 * (the platform's included) are never counted or shown.
 *
 * @phpstan-type HistoryItem array{group_ulid: string, kind: string, buckets: array{available: int, locked: int, pending_cash_out: int}, task: Task|null, cash_in: CashIn|null, cash_out: CashOut|null, created_at: Carbon}
 */
class WalletHistoryQuery
{
    public const SCOPE = 'wallet.history';

    public const PER_PAGE = 20;

    public function __construct(private readonly User $user) {}

    /**
     * @return array{0: list<HistoryItem>, 1: string|null}
     */
    public function page(?string $cursor): array
    {
        $query = LedgerEntry::query()
            ->select('group_ulid')
            ->distinct()
            ->where('wallet_user_id', $this->user->id)
            ->orderByDesc('group_ulid');

        if ($cursor !== null) {
            [$after] = PageCursor::decode($cursor, self::SCOPE, $this->user->id, 1);
            $query->where('group_ulid', '<', $after);
        }

        [$groups, $next] = PageCursor::page($query, self::PER_PAGE, self::SCOPE, $this->user->id, fn (LedgerEntry $row) => [$row->group_ulid]);
        $ulids = $groups->pluck('group_ulid')->all();

        if ($ulids === []) {
            return [[], $next];
        }

        $legs = LedgerEntry::query()
            ->where('wallet_user_id', $this->user->id)
            ->whereIn('group_ulid', $ulids)
            ->with([
                'task' => fn ($q) => $q->withTrashed()->select(['id', 'ulid', 'title']),
                'cashIn' => fn ($q) => $q->select(['id', 'ulid']),
                'cashOut' => fn ($q) => $q->select(['id', 'ulid']),
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('group_ulid');

        return [array_map(fn (string $ulid) => $this->item($ulid, $legs[$ulid]), $ulids), $next];
    }

    /**
     * @param  Collection<int, LedgerEntry>  $legs
     * @return HistoryItem
     */
    private function item(string $ulid, Collection $legs): array
    {
        /** @var LedgerEntry $first */
        $first = $legs->first();
        $buckets = ['available' => 0, 'locked' => 0, 'pending_cash_out' => 0];

        foreach ($legs as $leg) {
            $buckets[$leg->bucket->value] += $leg->amount;
        }

        return [
            'group_ulid' => $ulid,
            'kind' => $this->kind($legs->map(fn (LedgerEntry $leg) => $leg->type)->unique()->all(), $buckets),
            'buckets' => $buckets,
            'task' => $legs->first(fn (LedgerEntry $leg) => $leg->task !== null)?->task,
            'cash_in' => $legs->first(fn (LedgerEntry $leg) => $leg->cashIn !== null)?->cashIn,
            'cash_out' => $legs->first(fn (LedgerEntry $leg) => $leg->cashOut !== null)?->cashOut,
            'created_at' => $first->created_at,
        ];
    }

    /**
     * Named by this wallet's own legs: a poster's dispute split has a release
     * and a refund leg and reads as a refund; a payout completion only takes
     * points out of pending_cash_out.
     *
     * @param  array<int, LedgerType>  $types
     * @param  array{available: int, locked: int, pending_cash_out: int}  $buckets
     */
    private function kind(array $types, array $buckets): string
    {
        $has = fn (LedgerType $type) => in_array($type, $types, true);

        return match (true) {
            $has(LedgerType::Adjustment) => 'adjustment',
            $has(LedgerType::CashIn) => 'cash_in',
            $has(LedgerType::CashOutReversal) => 'cash_out_refunded',
            $has(LedgerType::CashOutFee), $has(LedgerType::CashOut) && $buckets[LedgerBucket::PendingCashOut->value] < 0 => 'cash_out_paid',
            $has(LedgerType::CashOut) => 'cash_out_requested',
            $has(LedgerType::EscrowLock) => 'task_posted',
            $has(LedgerType::TaskPayout) => 'task_paid',
            $has(LedgerType::Refund) => 'task_refunded',
            $has(LedgerType::EscrowRelease) => 'task_settled',
            default => 'fee',
        };
    }
}
