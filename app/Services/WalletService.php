<?php

namespace App\Services;

use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\AdminUser;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\Dispute;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use App\Models\Wallet;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only code that writes wallets and ledger_entries (golden rules 1-5).
 *
 * Each public method only describes the legs of one money event; post() runs
 * it: one transaction, wallets locked in ascending user_id order, replay or
 * conflict check on the idempotency key, balance check, insert-only ledger
 * rows sharing one group_ulid, and one version bump per touched wallet.
 *
 * It never changes task, dispute or cash-out statuses and never checks tiers,
 * limits or permissions; the calling services do, in their own transaction.
 *
 * @phpstan-type Leg array{0: int, 1: LedgerType, 2: LedgerBucket, 3: int}
 * @phpstan-type Links array{task_id?: int, cash_in_id?: int, cash_out_id?: int, dispute_id?: int, admin_user_id?: int, reason?: string}
 */
class WalletService
{
    /**
     * Columns that must match for a repeated key to count as a replay.
     */
    private const COMPARED = ['wallet_user_id', 'type', 'bucket', 'amount', 'task_id', 'cash_in_id', 'cash_out_id', 'dispute_id', 'admin_user_id', 'reason'];

    private const LINKS = ['task_id' => null, 'cash_in_id' => null, 'cash_out_id' => null, 'dispute_id' => null, 'admin_user_id' => null, 'reason' => null];

    /**
     * idempotency_key is VARCHAR(100) and each leg appends ":{n}".
     */
    private const MAX_KEY_LENGTH = 96;

    public function __construct(private readonly FeeCalculator $fees) {}

    /**
     * Posting a task: the points move from the poster's available into locked.
     */
    public function lockForTask(Task $task, string $key): LedgerGroup
    {
        return $this->post($key, ['task_id' => $task->id], [
            [$task->poster_id, LedgerType::EscrowLock, LedgerBucket::Available, -$task->points],
            [$task->poster_id, LedgerType::EscrowLock, LedgerBucket::Locked, $task->points],
        ]);
    }

    /**
     * Confirm or auto-release: the escrow goes to the worker minus tasks.fee
     * (fixed when the task was posted), which goes to the platform.
     */
    public function releaseToWorker(Task $task, string $key): LedgerGroup
    {
        if ($task->worker_id === null) {
            throw new InvalidWalletOperation('The task has no worker to pay.');
        }

        $platform = $this->platformUserId();

        return $this->post($key, ['task_id' => $task->id], [
            [$task->poster_id, LedgerType::EscrowRelease, LedgerBucket::Locked, -$task->points],
            [$task->worker_id, LedgerType::TaskPayout, LedgerBucket::Available, $task->points - $task->fee],
            [$platform, LedgerType::PlatformFee, LedgerBucket::Available, $task->fee],
        ]);
    }

    /**
     * Cancel, expiry or a dispute ruled for the poster: the escrow returns to
     * the poster's available.
     */
    public function refundPoster(Task $task, string $key): LedgerGroup
    {
        return $this->post($key, ['task_id' => $task->id], [
            [$task->poster_id, LedgerType::Refund, LedgerBucket::Locked, -$task->points],
            [$task->poster_id, LedgerType::Refund, LedgerBucket::Available, $task->points],
        ]);
    }

    /**
     * A dispute split: the worker gets the share minus the split fee (capped at
     * the share), the platform the fee, and the poster the rest. Zero legs are
     * not written.
     */
    public function splitDispute(Dispute $dispute, int $workerShare, string $key): LedgerGroup
    {
        $task = $dispute->task()->withTrashed()->firstOrFail();

        if ($workerShare < 0 || $workerShare > $task->points) {
            throw new InvalidWalletOperation('The worker share must be between 0 and the task points.');
        }

        if ($workerShare > 0 && $task->worker_id === null) {
            throw new InvalidWalletOperation('The task has no worker to pay.');
        }

        $fee = $this->fees->splitFee($workerShare);
        $platform = $this->platformUserId();

        return $this->post($key, ['task_id' => $task->id, 'dispute_id' => $dispute->id], [
            [$task->poster_id, LedgerType::EscrowRelease, LedgerBucket::Locked, -$task->points],
            [(int) $task->worker_id, LedgerType::TaskPayout, LedgerBucket::Available, $workerShare - $fee],
            [$platform, LedgerType::PlatformFee, LedgerBucket::Available, $fee],
            [$task->poster_id, LedgerType::Refund, LedgerBucket::Available, $task->points - $workerShare],
        ]);
    }

    /**
     * A paid cash-in, credited only after a verified provider webhook (boundary event).
     */
    public function creditCashIn(CashIn $cashIn, string $key): LedgerGroup
    {
        return $this->post($key, ['cash_in_id' => $cashIn->id], [
            [$cashIn->user_id, LedgerType::CashIn, LedgerBucket::Available, $cashIn->points],
        ]);
    }

    /**
     * A cash-out request: the points (fee included) move from available into
     * pending_cash_out. Refused when the wallet is cash-out frozen.
     */
    public function debitCashOut(CashOut $cashOut, string $key): LedgerGroup
    {
        $frozen = function (Collection $wallets) use ($cashOut): void {
            if ($wallets[$cashOut->user_id]->cash_out_frozen) {
                throw new CashOutFrozen;
            }
        };

        return $this->post($key, ['cash_out_id' => $cashOut->id], [
            [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::Available, -$cashOut->points],
            [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::PendingCashOut, $cashOut->points],
        ], $frozen);
    }

    /**
     * The payout is confirmed: the net leaves the system (boundary event) and
     * the fee goes to the platform.
     */
    public function completeCashOut(CashOut $cashOut, string $key): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post($key, ['cash_out_id' => $cashOut->id], [
            [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::PendingCashOut, -$cashOut->net_amount],
            [$cashOut->user_id, LedgerType::CashOutFee, LedgerBucket::PendingCashOut, -$cashOut->fee],
            [$platform, LedgerType::CashOutFee, LedgerBucket::Available, $cashOut->fee],
        ]);
    }

    /**
     * The payout failed: everything returns to available, even on a frozen wallet.
     */
    public function reverseCashOut(CashOut $cashOut, string $key): LedgerGroup
    {
        return $this->post($key, ['cash_out_id' => $cashOut->id], [
            [$cashOut->user_id, LedgerType::CashOutReversal, LedgerBucket::PendingCashOut, -$cashOut->points],
            [$cashOut->user_id, LedgerType::CashOutReversal, LedgerBucket::Available, $cashOut->points],
        ]);
    }

    /**
     * An admin correction: the user's available moves by $amount, against the
     * platform's available. Admin logging and second-admin approval belong to
     * AdminService (Phase 8), in the same outer transaction.
     */
    public function adjust(User $user, int $amount, AdminUser $admin, string $reason, string $key): LedgerGroup
    {
        if ($amount === 0) {
            throw new InvalidWalletOperation('An adjustment must move at least one point.');
        }

        if (trim($reason) === '') {
            throw new InvalidWalletOperation('An adjustment needs a reason.');
        }

        $platform = $this->platformUserId();

        return $this->post($key, ['admin_user_id' => $admin->id, 'reason' => $reason], [
            [$user->id, LedgerType::Adjustment, LedgerBucket::Available, $amount],
            [$platform, LedgerType::Adjustment, LedgerBucket::Available, -$amount],
        ]);
    }

    /**
     * Run one money event described by its legs, in the order given.
     *
     * @param  Links  $links  columns shared by every row of the group
     * @param  list<Leg>  $legs  zero-amount legs are dropped
     * @param  (Closure(Collection<int, Wallet>): void)|null  $guard  extra check on the locked wallets, after the replay check
     */
    private function post(string $key, array $links, array $legs, ?Closure $guard = null): LedgerGroup
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH) {
            throw new InvalidWalletOperation('The idempotency key must be 1 to '.self::MAX_KEY_LENGTH.' characters.');
        }

        $rows = [];
        foreach ($legs as [$userId, $type, $bucket, $amount]) {
            if ($amount !== 0) {
                $rows[] = ['wallet_user_id' => $userId, 'type' => $type->value, 'bucket' => $bucket->value, 'amount' => $amount] + $links + self::LINKS;
            }
        }

        if ($rows === []) {
            throw new InvalidWalletOperation('A wallet operation must move at least one point.');
        }

        try {
            return DB::transaction(function () use ($key, $rows, $guard): LedgerGroup {
                $wallets = $this->lockWallets(array_column($rows, 'wallet_user_id'));

                // After the locks: a concurrent call with this key has committed by now.
                if ($existing = $this->existingGroup($key, $rows)) {
                    return $existing;
                }

                try {
                    if ($guard !== null) {
                        $guard($wallets);
                    }

                    return $this->write($key, $rows, $wallets);
                } catch (InsufficientPoints|CashOutFrozen $e) {
                    // Nothing is written yet. Inside an outer transaction the read above can
                    // miss a group committed meanwhile; a locking read sees it.
                    return $this->existingGroup($key, $rows, lock: true) ?? throw $e;
                }
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Another transaction inserted this key first (e.g. when called inside an
            // outer transaction whose snapshot predates it); a locking read sees it.
            return $this->existingGroup($key, $rows, lock: true) ?? throw $e;
        }
    }

    /**
     * Lock every wallet involved, in ascending user_id order (no deadlocks).
     *
     * @param  list<int>  $userIds
     * @return Collection<int, Wallet>
     */
    private function lockWallets(array $userIds): Collection
    {
        $ids = array_values(array_unique($userIds));
        sort($ids);

        $wallets = Wallet::query()->whereIn('user_id', $ids)->orderBy('user_id')->lockForUpdate()->get()->keyBy('user_id');

        if ($wallets->count() !== count($ids)) {
            throw new InvalidWalletOperation('A wallet involved in this operation does not exist.');
        }

        return $wallets;
    }

    /**
     * The group already written with this key: a replay when its rows match,
     * an IdempotencyConflict when they don't, null when the key is new.
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    private function existingGroup(string $key, array $rows, bool $lock = false): ?LedgerGroup
    {
        $query = LedgerEntry::query()
            ->where('idempotency_key', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $key).':%')
            ->orderBy('id');

        if ($lock) {
            $query->sharedLock();
        }

        // LIKE 'k:%' also matches the legs of a key such as 'k:x'; keep only 'k:{n}'.
        $pattern = '/\A'.preg_quote($key, '/').':\d+\z/';
        $entries = $query->get()->filter(fn (LedgerEntry $e) => preg_match($pattern, $e->idempotency_key) === 1)->values();

        if ($entries->isEmpty()) {
            return null;
        }

        $stored = $entries->map(fn (LedgerEntry $e) => $this->comparable($e->getAttributes()))->all();
        $wanted = array_map(fn (array $row) => $this->comparable($row), $rows);

        $groups = $entries->pluck('group_ulid')->unique();

        if ($stored !== $wanted || $groups->count() !== 1) {
            throw new IdempotencyConflict;
        }

        return new LedgerGroup((string) $groups->first(), $entries, true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string|null>
     */
    private function comparable(array $attributes): array
    {
        return array_map(fn (string $column) => isset($attributes[$column]) ? (string) $attributes[$column] : null, self::COMPARED);
    }

    /**
     * Check balances, insert the rows with balance_after and update each wallet once.
     *
     * @param  list<array<string, int|string|null>>  $rows
     * @param  Collection<int, Wallet>  $wallets
     */
    private function write(string $key, array $rows, Collection $wallets): LedgerGroup
    {
        $balances = [];
        $earned = [];
        $cashedIn = [];

        foreach ($rows as $n => $row) {
            $userId = (int) $row['wallet_user_id'];
            $bucket = (string) $row['bucket'];
            $amount = (int) $row['amount'];
            $after = ($balances[$userId][$bucket] ?? (int) $wallets[$userId]->{$bucket}) + $amount;

            if ($after < 0) {
                throw new InsufficientPoints;
            }

            $balances[$userId][$bucket] = $after;
            $rows[$n]['balance_after'] = $after;

            if ($row['type'] === LedgerType::TaskPayout->value) {
                $earned[$userId] = ($earned[$userId] ?? 0) + $amount;
            } elseif ($row['type'] === LedgerType::CashIn->value) {
                $cashedIn[$userId] = ($cashedIn[$userId] ?? 0) + $amount;
            }
        }

        $groupUlid = (string) Str::ulid();
        $entries = new Collection;

        foreach ($rows as $n => $row) {
            $entries->push(LedgerEntry::query()->forceCreate($row + [
                'group_ulid' => $groupUlid,
                'idempotency_key' => "{$key}:".($n + 1),
            ]));
        }

        foreach ($balances as $userId => $buckets) {
            $wallet = $wallets[$userId];
            $wallet->forceFill($buckets + [
                'lifetime_earned' => $wallet->lifetime_earned + ($earned[$userId] ?? 0),
                'lifetime_cash_in' => $wallet->lifetime_cash_in + ($cashedIn[$userId] ?? 0),
                'version' => $wallet->version + 1,
            ])->save();
        }

        return new LedgerGroup($groupUlid, $entries, false);
    }

    /**
     * The platform (fee) wallet's user id; looked up once per call, before the
     * transaction, and locked with the others in post().
     */
    private function platformUserId(): int
    {
        return (int) User::query()->where('phone', config('bayanihan.platform_user_phone'))->valueOrFail('id');
    }
}
