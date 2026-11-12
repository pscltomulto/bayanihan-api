<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidTransition;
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
use LogicException;

/**
 * The only code that writes wallets and ledger_entries (golden rules 1-5), and
 * the money guard: one record's settlement can never consume another's escrow.
 *
 * Each public method only describes one money event: it re-reads its record
 * under lock and returns the legs. post() runs it: one transaction, the record
 * row locked first and then the wallets in ascending user_id order, a replay or
 * conflict check on the idempotency key, the escrow and balance checks,
 * insert-only ledger rows sharing one group_ulid, and one version bump per
 * touched wallet.
 *
 * Keys are derived here for every record operation (lock:task:{id},
 * settle:task:{id}, cashin:{id}, cashout:{id}:request, settle:cashout:{id});
 * only adjust() takes the caller's key.
 *
 * It never changes task, dispute or cash-out statuses and never checks tiers,
 * limits or permissions; the calling services do, in their own transaction
 * (see docs/decisions/0002-phase-2-wallet.md for the nesting contract).
 *
 * @phpstan-type Leg array{0: int, 1: LedgerType, 2: LedgerBucket, 3: int}
 * @phpstan-type Links array{task_id?: int, cash_in_id?: int, cash_out_id?: int, dispute_id?: int, admin_user_id?: int, reason?: string}
 * @phpstan-type Operation array{links: Links, legs: list<Leg>, check?: Closure(Collection<int, Wallet>): void}
 * @phpstan-type Row array{wallet_user_id: int, type: string, bucket: string, amount: int, task_id: int|null, cash_in_id: int|null, cash_out_id: int|null, dispute_id: int|null, admin_user_id: int|null, reason: string|null}
 */
class WalletService
{
    /**
     * Columns that must match for a repeated key to count as a replay.
     */
    private const COMPARED = ['wallet_user_id', 'type', 'bucket', 'amount', 'task_id', 'cash_in_id', 'cash_out_id', 'dispute_id', 'admin_user_id', 'reason'];

    /**
     * Legs that split a worker's gross share between payout and fee. A replay
     * compares only their total, so a retried split still replays after the
     * fee setting changed (decision 0002, addendum).
     */
    private const GROSS_TYPES = ['task_payout', 'platform_fee'];

    private const LINKS = ['task_id' => null, 'cash_in_id' => null, 'cash_out_id' => null, 'dispute_id' => null, 'admin_user_id' => null, 'reason' => null];

    /**
     * idempotency_key is VARCHAR(100) and each leg appends ":{n}".
     */
    private const MAX_KEY_LENGTH = 96;

    /**
     * Prefix of every stored adjustment key, so a caller key can never collide
     * with a derived record key such as settle:task:{id} or cashin:{id}.
     */
    private const ADJUST_PREFIX = 'adjust:';

    /**
     * Largest adjustment, either way, in points.
     */
    public const MAX_ADJUSTMENT = 1_000_000;

    private ?int $platformUserId = null;

    public function __construct(private readonly FeeCalculator $fees) {}

    /**
     * Open the user's zero wallet; the only place a wallet row is created. No
     * ledger rows are written. Idempotent: an existing wallet is returned as
     * is (cashOutFrozen applies only when the wallet is created, e.g. the
     * platform wallet).
     */
    public function openWallet(User $user, bool $cashOutFrozen = false): Wallet
    {
        if ($existing = Wallet::query()->find($user->id)) {
            return $existing;
        }

        $wallet = new Wallet;
        $wallet->forceFill(['user_id' => $user->id, 'cash_out_frozen' => $cashOutFrozen]);

        try {
            $wallet->save();
        } catch (UniqueConstraintViolationException) {
            // Opened concurrently; MySQL rolls back only the failed statement.
            return Wallet::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        }

        return $wallet->refresh();
    }

    /**
     * Posting a task: the points move from the poster's available into locked.
     */
    public function lockForTask(Task $task): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post("lock:task:{$task->id}", function () use ($task, $platform): array {
            $task = $this->lockTask($task->id, $platform);

            return [
                'links' => ['task_id' => $task->id],
                'legs' => [
                    [$task->poster_id, LedgerType::EscrowLock, LedgerBucket::Available, -$task->points],
                    [$task->poster_id, LedgerType::EscrowLock, LedgerBucket::Locked, $task->points],
                ],
                'check' => function () use ($task): void {
                    if ($this->lockedNet($task) !== 0) {
                        throw new InvalidWalletOperation('The task already has escrow.');
                    }
                },
            ];
        });
    }

    /**
     * Confirm or auto-release: the escrow goes to the worker minus tasks.fee
     * (fixed when the task was posted), which goes to the platform.
     */
    public function releaseToWorker(Task $task): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post("settle:task:{$task->id}", function () use ($task, $platform): array {
            $task = $this->lockTask($task->id, $platform);

            if ($task->worker_id === null) {
                throw new InvalidWalletOperation('The task has no worker to pay.');
            }

            return [
                'links' => ['task_id' => $task->id],
                'legs' => [
                    [$task->poster_id, LedgerType::EscrowRelease, LedgerBucket::Locked, -$task->points],
                    [$task->worker_id, LedgerType::TaskPayout, LedgerBucket::Available, $task->points - $task->fee],
                    [$platform, LedgerType::PlatformFee, LedgerBucket::Available, $task->fee],
                ],
                'check' => fn () => $this->requireEscrow($task),
            ];
        });
    }

    /**
     * Cancel, expiry or a dispute ruled for the poster: the escrow returns to
     * the poster's available.
     */
    public function refundPoster(Task $task): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post("settle:task:{$task->id}", function () use ($task, $platform): array {
            $task = $this->lockTask($task->id, $platform);

            return [
                'links' => ['task_id' => $task->id],
                'legs' => [
                    [$task->poster_id, LedgerType::Refund, LedgerBucket::Locked, -$task->points],
                    [$task->poster_id, LedgerType::Refund, LedgerBucket::Available, $task->points],
                ],
                'check' => fn () => $this->requireEscrow($task),
            ];
        });
    }

    /**
     * A dispute split: the worker gets the share minus the split fee (capped at
     * the share), the platform the fee, and the poster the rest. Zero legs are
     * not written.
     *
     * Locks the task row before the dispute row; DisputeService must use the
     * same order in its own transaction.
     */
    public function splitDispute(Dispute $dispute, int $workerShare): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post("settle:task:{$dispute->task_id}", function () use ($dispute, $workerShare, $platform): array {
            $task = $this->lockTask($dispute->task_id, $platform);
            $dispute = Dispute::query()->whereKey($dispute->id)->lockForUpdate()->firstOrFail();

            if ($dispute->task_id !== $task->id) {
                throw new InvalidWalletOperation('The dispute does not belong to the task.');
            }

            if ($workerShare < 0 || $workerShare > $task->points) {
                throw new InvalidWalletOperation('The worker share must be between 0 and the task points.');
            }

            if ($workerShare > 0 && $task->worker_id === null) {
                throw new InvalidWalletOperation('The task has no worker to pay.');
            }

            $fee = $this->fees->splitFee($workerShare);

            return [
                'links' => ['task_id' => $task->id, 'dispute_id' => $dispute->id],
                'legs' => [
                    [$task->poster_id, LedgerType::EscrowRelease, LedgerBucket::Locked, -$task->points],
                    [(int) $task->worker_id, LedgerType::TaskPayout, LedgerBucket::Available, $workerShare - $fee],
                    [$platform, LedgerType::PlatformFee, LedgerBucket::Available, $fee],
                    [$task->poster_id, LedgerType::Refund, LedgerBucket::Available, $task->points - $workerShare],
                ],
                'check' => fn () => $this->requireEscrow($task),
            ];
        });
    }

    /**
     * A paid cash-in, credited only after a verified provider webhook (boundary event).
     */
    public function creditCashIn(CashIn $cashIn): LedgerGroup
    {
        return $this->post("cashin:{$cashIn->id}", function () use ($cashIn): array {
            $cashIn = CashIn::query()->whereKey($cashIn->id)->lockForUpdate()->firstOrFail();

            if ($cashIn->status !== CashInStatus::Paid || $cashIn->points <= 0) {
                throw new InvalidWalletOperation('Only a paid cash-in with points can be credited.');
            }

            return [
                'links' => ['cash_in_id' => $cashIn->id],
                'legs' => [[$cashIn->user_id, LedgerType::CashIn, LedgerBucket::Available, $cashIn->points]],
            ];
        });
    }

    /**
     * A cash-out request: the points (fee included) move from available into
     * pending_cash_out. Refused when the wallet is cash-out frozen.
     */
    public function debitCashOut(CashOut $cashOut): LedgerGroup
    {
        return $this->post("cashout:{$cashOut->id}:request", function () use ($cashOut): array {
            $cashOut = $this->lockCashOut($cashOut->id);

            return [
                'links' => ['cash_out_id' => $cashOut->id],
                'legs' => [
                    [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::Available, -$cashOut->points],
                    [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::PendingCashOut, $cashOut->points],
                ],
                'check' => function (Collection $wallets) use ($cashOut): void {
                    if ($wallets[$cashOut->user_id]->cash_out_frozen) {
                        throw new CashOutFrozen;
                    }

                    if ($this->pendingNet($cashOut) !== 0) {
                        throw new InvalidWalletOperation('The cash-out was already debited.');
                    }
                },
            ];
        });
    }

    /**
     * The payout is confirmed: the net leaves the system (boundary event) and
     * the fee goes to the platform. Shares its key with reverseCashOut().
     */
    public function completeCashOut(CashOut $cashOut): LedgerGroup
    {
        $platform = $this->platformUserId();

        return $this->post("settle:cashout:{$cashOut->id}", function () use ($cashOut, $platform): array {
            $cashOut = $this->lockCashOut($cashOut->id);

            return [
                'links' => ['cash_out_id' => $cashOut->id],
                'legs' => [
                    [$cashOut->user_id, LedgerType::CashOut, LedgerBucket::PendingCashOut, -$cashOut->net_amount],
                    [$cashOut->user_id, LedgerType::CashOutFee, LedgerBucket::PendingCashOut, -$cashOut->fee],
                    [$platform, LedgerType::CashOutFee, LedgerBucket::Available, $cashOut->fee],
                ],
                'check' => fn () => $this->requirePending($cashOut),
            ];
        });
    }

    /**
     * The payout failed: everything returns to available, even on a frozen wallet.
     */
    public function reverseCashOut(CashOut $cashOut): LedgerGroup
    {
        return $this->post("settle:cashout:{$cashOut->id}", function () use ($cashOut): array {
            $cashOut = $this->lockCashOut($cashOut->id);

            return [
                'links' => ['cash_out_id' => $cashOut->id],
                'legs' => [
                    [$cashOut->user_id, LedgerType::CashOutReversal, LedgerBucket::PendingCashOut, -$cashOut->points],
                    [$cashOut->user_id, LedgerType::CashOutReversal, LedgerBucket::Available, $cashOut->points],
                ],
                'check' => fn () => $this->requirePending($cashOut),
            ];
        });
    }

    /**
     * The payout job's freeze check, inside the caller's transaction (after it
     * locked the cash-out): the wallet stays locked until that transaction ends,
     * so a freeze either lands before the claim or waits for it.
     *
     * @throws CashOutFrozen
     */
    public function lockForPayout(CashOut $cashOut): Wallet
    {
        $wallet = Wallet::query()->whereKey($cashOut->user_id)->lockForUpdate()->first()
            ?? throw new InvalidWalletOperation('A wallet involved in this operation does not exist.');

        if ($wallet->cash_out_frozen) {
            throw new CashOutFrozen;
        }

        return $wallet;
    }

    /**
     * An admin correction: the user's available moves by $amount, against the
     * platform's available. The key comes from the admin request (at most 89
     * characters) and is stored as adjust:{key}. Admin logging
     * and second-admin approval belong to AdminService (Phase 8), in the same
     * outer transaction.
     */
    public function adjust(User $user, int $amount, AdminUser $admin, string $reason, string $key): LedgerGroup
    {
        $key = self::ADJUST_PREFIX.$this->normalizeKey($key, self::MAX_KEY_LENGTH - strlen(self::ADJUST_PREFIX));

        if ($amount === 0 || abs($amount) > self::MAX_ADJUSTMENT) {
            throw new InvalidWalletOperation('An adjustment must be between 1 and '.self::MAX_ADJUSTMENT.' points either way.');
        }

        if (trim($reason) === '' || mb_strlen($reason) > 255) {
            throw new InvalidWalletOperation('An adjustment needs a reason of at most 255 characters.');
        }

        $platform = $this->platformUserId();

        if ($user->id === $platform) {
            throw new InvalidWalletOperation('The platform wallet cannot be the target of an adjustment.');
        }

        if (! $admin->exists || ! AdminUser::query()->whereKey($admin->getKey())->exists()) {
            throw new InvalidWalletOperation('The adjusting admin does not exist.');
        }

        return $this->post($key, fn (): array => [
            'links' => ['admin_user_id' => $admin->id, 'reason' => $reason],
            'legs' => [
                [$user->id, LedgerType::Adjustment, LedgerBucket::Available, $amount],
                [$platform, LedgerType::Adjustment, LedgerBucket::Available, -$amount],
            ],
        ]);
    }

    public function holdsPoints(User $user): bool
    {
        return Wallet::query()->whereKey($user->id)->whereRaw('available + locked + pending_cash_out > 0')->exists();
    }

    public function adjustmentRan(string $key): bool
    {
        return LedgerEntry::query()->where('idempotency_key', self::ADJUST_PREFIX.strtolower($key).':1')->exists();
    }

    /**
     * Fraud review's cash-out freeze. It moves no points, so it writes no
     * ledger row and leaves version alone: version counts ledger groups
     * (decision 0008, D12). The console service that calls it writes the log.
     * Freezing a frozen wallet (or unfreezing an open one) is INVALID_TRANSITION.
     */
    public function setCashOutFrozen(User $user, bool $frozen, AdminUser $admin, string $reason): Wallet
    {
        if (trim($reason) === '' || mb_strlen($reason) > 255) {
            throw new InvalidWalletOperation('A cash-out freeze needs a reason of at most 255 characters.');
        }

        if ($user->id === $this->platformUserId()) {
            throw new InvalidWalletOperation('The platform wallet cannot be frozen or unfrozen.');
        }

        if (! $admin->exists) {
            throw new InvalidWalletOperation('The freezing admin does not exist.');
        }

        return DB::transaction(function () use ($user, $frozen): Wallet {
            $wallet = Wallet::query()->whereKey($user->id)->lockForUpdate()->first()
                ?? throw new InvalidWalletOperation('A wallet involved in this operation does not exist.');

            if ($wallet->cash_out_frozen === $frozen) {
                throw new InvalidTransition($frozen ? 'frozen' : 'unfrozen', $frozen ? 'Cash-out is already frozen for this user.' : 'Cash-out is not frozen for this user.');
            }

            $wallet->forceFill(['cash_out_frozen' => $frozen])->save();

            return $wallet;
        }, 3);
    }

    /**
     * Run one money event.
     *
     * Inside one transaction: $prepare locks and re-reads its record (lock order:
     * the record row first, then the wallets in ascending user_id), and returns
     * the legs in order (zero legs dropped), the links shared by every row and an
     * optional check that runs after the replay check.
     *
     * @param  Closure(): Operation  $prepare
     */
    private function post(string $key, Closure $prepare): LedgerGroup
    {
        $key = $this->normalizeKey($key);
        $rows = [];

        try {
            return DB::transaction(function () use ($key, $prepare, &$rows): LedgerGroup {
                $operation = $prepare();
                $rows = $this->rows($operation['links'], $operation['legs']);
                $wallets = $this->lockWallets(array_column($rows, 'wallet_user_id'));

                // After the locks: a concurrent call with this key has committed by now.
                if ($existing = $this->existingGroup($key, $rows)) {
                    return $existing;
                }

                try {
                    if (isset($operation['check'])) {
                        $operation['check']($wallets);
                    }

                    return $this->write($key, $rows, $wallets);
                } catch (InsufficientPoints|CashOutFrozen|InvalidWalletOperation $e) {
                    // Nothing is written yet. Inside an outer transaction the reads above can
                    // miss a group committed meanwhile; a locking read sees it.
                    return $this->existingGroup($key, $rows, lock: true) ?? throw $e;
                }
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Another transaction inserted this key first (e.g. when called inside an
            // outer transaction whose snapshot predates it); a locking read sees it.
            return ($rows === [] ? null : $this->existingGroup($key, $rows, lock: true)) ?? throw $e;
        }
    }

    /**
     * Lowercase the key and allow only [a-z0-9:_-], 1 to $max characters.
     */
    private function normalizeKey(string $key, int $max = self::MAX_KEY_LENGTH): string
    {
        $key = strtolower($key);

        if (strlen($key) > $max || preg_match('/\A[a-z0-9:_-]+\z/', $key) !== 1) {
            throw new InvalidWalletOperation("The idempotency key must be 1 to {$max} characters of a-z, 0-9, colon, underscore or dash.");
        }

        return $key;
    }

    /**
     * @param  Links  $links
     * @param  list<Leg>  $legs
     * @return list<Row>
     */
    private function rows(array $links, array $legs): array
    {
        $rows = [];

        foreach ($legs as [$userId, $type, $bucket, $amount]) {
            if ($amount !== 0) {
                $rows[] = ['wallet_user_id' => $userId, 'type' => $type->value, 'bucket' => $bucket->value, 'amount' => $amount] + $links + self::LINKS;
            }
        }

        if ($rows === []) {
            throw new InvalidWalletOperation('A wallet operation must move at least one point.');
        }

        return $rows;
    }

    /**
     * Lock and re-read a task; its database values are the ones used.
     */
    private function lockTask(int $taskId, int $platform): Task
    {
        $task = Task::withTrashed()->whereKey($taskId)->lockForUpdate()->firstOrFail();

        if ($task->points <= 0 || $task->fee < 0 || $task->fee > $task->points) {
            throw new InvalidWalletOperation('The task points or fee are not valid.');
        }

        if ($task->worker_id === $task->poster_id || in_array($platform, [$task->poster_id, $task->worker_id], true)) {
            throw new InvalidWalletOperation('The task poster and worker must be two different users.');
        }

        return $task;
    }

    /**
     * Lock and re-read a cash-out; its database values are the ones used.
     */
    private function lockCashOut(int $cashOutId): CashOut
    {
        $cashOut = CashOut::query()->whereKey($cashOutId)->lockForUpdate()->firstOrFail();

        if ($cashOut->points <= 0 || $cashOut->fee < 0 || $cashOut->net_amount + $cashOut->fee !== $cashOut->points) {
            throw new InvalidWalletOperation('The cash-out points, fee and net amount do not add up.');
        }

        return $cashOut;
    }

    /**
     * Net points this task holds in its poster's locked bucket.
     */
    private function lockedNet(Task $task): int
    {
        return (int) LedgerEntry::query()
            ->where('task_id', $task->id)
            ->where('wallet_user_id', $task->poster_id)
            ->where('bucket', LedgerBucket::Locked->value)
            ->sum('amount');
    }

    private function requireEscrow(Task $task): void
    {
        if ($this->lockedNet($task) !== $task->points) {
            throw new InvalidWalletOperation('The task has no matching escrow.');
        }
    }

    /**
     * Net points this cash-out holds in its user's pending_cash_out bucket.
     */
    private function pendingNet(CashOut $cashOut): int
    {
        return (int) LedgerEntry::query()
            ->where('cash_out_id', $cashOut->id)
            ->where('wallet_user_id', $cashOut->user_id)
            ->where('bucket', LedgerBucket::PendingCashOut->value)
            ->sum('amount');
    }

    private function requirePending(CashOut $cashOut): void
    {
        if ($this->pendingNet($cashOut) !== $cashOut->points) {
            throw new InvalidWalletOperation('The cash-out has no matching pending points.');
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
     * The group already written with this key: a replay when it describes the
     * same operation, an IdempotencyConflict when it doesn't, null when the key is new.
     *
     * @param  list<Row>  $rows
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

        $groups = $entries->pluck('group_ulid')->unique();
        $stored = $this->signature($entries->map(fn (LedgerEntry $e) => $e->getAttributes())->all());

        if ($stored !== $this->signature($rows) || $groups->count() !== 1) {
            throw new IdempotencyConflict;
        }

        return new LedgerGroup((string) $groups->first(), $entries, true);
    }

    /**
     * What identifies an operation: every row's compared columns, except that
     * payout and fee legs count only by their total (the worker's gross share)
     * plus the wallet the payout goes to.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<mixed>
     */
    private function signature(array $rows): array
    {
        $signature = [];
        $gross = 0;
        $payees = [];

        foreach ($rows as $row) {
            if (in_array($row['type'], self::GROSS_TYPES, true)) {
                $gross += (int) $row['amount'];

                if ($row['type'] === LedgerType::TaskPayout->value) {
                    $payees[] = (string) $row['wallet_user_id'];
                }

                continue;
            }

            $signature[] = array_map(fn (string $column) => isset($row[$column]) ? (string) $row[$column] : null, self::COMPARED);
        }

        sort($payees);
        $signature[] = ['gross', $gross, $payees];

        return $signature;
    }

    /**
     * Check balances, insert the rows with balance_after and update each wallet once.
     *
     * @param  list<Row>  $rows
     * @param  Collection<int, Wallet>  $wallets
     */
    private function write(string $key, array $rows, Collection $wallets): LedgerGroup
    {
        $balances = [];
        $earned = [];
        $cashedIn = [];
        $inserts = [];

        foreach ($rows as $row) {
            $userId = $row['wallet_user_id'];
            $bucket = $row['bucket'];
            $after = ($balances[$userId][$bucket] ?? (int) $wallets[$userId]->{$bucket}) + $row['amount'];

            if ($after < 0) {
                throw new InsufficientPoints;
            }

            $balances[$userId][$bucket] = $after;
            $inserts[] = $row + ['balance_after' => $after];

            if ($row['type'] === LedgerType::TaskPayout->value) {
                $earned[$userId] = ($earned[$userId] ?? 0) + $row['amount'];
            } elseif ($row['type'] === LedgerType::CashIn->value) {
                $cashedIn[$userId] = ($cashedIn[$userId] ?? 0) + $row['amount'];
            }
        }

        $groupUlid = (string) Str::ulid();
        $entries = new Collection;

        foreach ($inserts as $n => $row) {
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
     * The platform (fee) wallet's user id, looked up once per service instance
     * (the service is scoped: one per request or job), before any transaction.
     */
    private function platformUserId(): int
    {
        if ($this->platformUserId === null) {
            $id = User::query()->where('phone', config('bayanihan.platform_user_phone'))->value('id');

            $this->platformUserId = $id === null ? throw new LogicException('The platform wallet is missing.') : (int) $id;
        }

        return $this->platformUserId;
    }
}
