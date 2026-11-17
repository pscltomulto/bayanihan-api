<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\FraudFlagKind;
use App\Enums\FraudFlagStatus;
use App\Enums\LedgerType;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Exceptions\Domain\FraudFlagNotOpen;
use App\Exceptions\Domain\InvalidTransition;
use App\Jobs\ProcessCashOut;
use App\Models\AdminUser;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CashOutService;
use App\Services\WalletService;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fraud flags (decision 0008, Q19; decision 0009 Q7, Q14): the pair-trading
 * and adjustment-split rules the daily job runs, the fast cash-in → cash-out
 * rule checked at the cash-out request (and swept daily), and the staff
 * review — clear a flag, or freeze and unfreeze a user's cash-out. A freeze
 * (or a suspension) taken from an open flag marks it actioned in the same
 * transaction; clearing a fast_cash_out flag releases its held cash-out.
 */
class FraudService
{
    public const TARGET_HOURS = 48;

    /** The daily sweeps look back this far, so a missed day is still covered. */
    public const SWEEP_HOURS = 48;

    private const SPLIT_WINDOW_HOURS = 24;

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly WalletService $wallets,
        private readonly CashOutService $cashOuts,
    ) {}

    /**
     * A pair_trading flag for a pair of users who completed at least
     * fraud.pair_tasks tasks with each other, either one posting, within
     * fraud.pair_days. A pair with an open flag gets none; a reviewed pair
     * only counts tasks completed after its last review (owner decision O4).
     * Returns the number of new flags.
     */
    public function detectPairTrading(): int
    {
        $since = now()->subDays((int) Settings::get('fraud.pair_days'));
        $tasks = DB::table('tasks')
            ->where('status', TaskStatus::Completed->value)
            ->whereNotNull('worker_id')
            ->where('completed_at', '>=', $since)
            ->selectRaw('LEAST(poster_id, worker_id) AS low_id, GREATEST(poster_id, worker_id) AS high_id, ulid, completed_at')
            ->orderBy('completed_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (object $task) => $task->low_id.':'.$task->high_id);

        $created = 0;

        foreach ($tasks as $pair => $rows) {
            $key = FraudFlagKind::PairTrading->value.':'.$pair;
            $last = FraudFlag::query()->where('dedupe_key', $key)->orderByDesc('id')->first();

            if ($last?->status === FraudFlagStatus::Open) {
                continue;
            }

            if ($last !== null) {
                $reviewedAt = $last->reviewed_at ?? $last->created_at;
                $rows = $rows->filter(fn (object $task) => Carbon::parse((string) $task->completed_at)->greaterThan($reviewedAt))->values();
            }

            if ($rows->count() < (int) Settings::get('fraud.pair_tasks')) {
                continue;
            }

            try {
                (new FraudFlag)->forceFill([
                    'kind' => FraudFlagKind::PairTrading,
                    'user_id' => (int) $rows->first()->low_id,
                    'other_user_id' => (int) $rows->first()->high_id,
                    'details' => ['task_ulids' => $rows->pluck('ulid')->values()->all(), 'count' => $rows->count()],
                    'status' => FraudFlagStatus::Open,
                    'dedupe_key' => $key,
                ])->save();
                $created++;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        return $created;
    }

    /**
     * A fast_cash_out flag's cash-out, still held for the review, goes back
     * to requested and is sent after commit. Lock order exception (0009 a):
     * that cash-out locks before the flag, as in the request that made both.
     */
    public function clear(AdminUser $staff, FraudFlag $flag, string $reason): FraudFlag
    {
        [$flag, $released] = DB::transaction(function () use ($staff, $flag, $reason): array {
            $this->gate->authorize($staff, AdminAbility::FraudManage);
            $cashOutUlid = $flag->kind === FraudFlagKind::FastCashOut ? ($flag->details['cash_out_ulid'] ?? null) : null;
            $cashOut = is_string($cashOutUlid) ? CashOut::query()->where('ulid', $cashOutUlid)->lockForUpdate()->first() : null;
            $flag = $this->lockFlag($staff, $flag->id);

            if ($flag->status !== FraudFlagStatus::Open) {
                throw new FraudFlagNotOpen;
            }

            $released = $cashOut !== null && $cashOut->status === CashOutStatus::Held && $cashOut->held_reason === CashOutService::HELD_FRAUD_REVIEW;

            if ($released) {
                $cashOut->forceFill(['status' => CashOutStatus::Requested, 'held_reason' => null])->save();
            }

            $this->review($staff, $flag, FraudFlagStatus::Cleared);
            $this->logger->write($staff, AdminAction::FraudClear, $flag, $reason,
                ['status' => FraudFlagStatus::Open->value],
                ['status' => FraudFlagStatus::Cleared->value] + ($released ? ['cash_out_released' => $cashOut->ulid] : []),
            );

            return [$flag, $released ? $cashOut : null];
        }, 3);

        if ($released !== null) {
            try {
                ProcessCashOut::dispatch($released);
            } catch (Throwable $e) {
                // Committed as requested: DispatchRequestedCashOuts queues it later.
                report($e);
            }
        }

        return $flag;
    }

    /**
     * Owner decisions Q7 and D2, inside CashOutService::request after the
     * debit: a cash-in paid within fraud.fast_cash_out_hours before the
     * request, with less than the cash-out's points earned as worker since the
     * newest one, holds the cash-out for review (fraud_review) and opens one
     * fast_cash_out flag for it.
     */
    public function checkFastCashOut(User $user, CashOut $cashOut): ?FraudFlag
    {
        $flag = $this->flagFastCashOut($user->id, $cashOut, now(), 'request');

        if ($flag !== null) {
            $cashOut->forceFill(['status' => CashOutStatus::Held, 'held_reason' => CashOutService::HELD_FRAUD_REVIEW])->save();
        }

        return $flag;
    }

    /**
     * Detection only: cash-outs of the last SWEEP_HOURS the request-time
     * check let through (the owner may have widened the window since) get a
     * flag; the cash-out is left as it is. Returns the number of new flags.
     */
    public function detectFastCashOuts(): int
    {
        $created = 0;

        CashOut::query()
            ->whereIn('status', CashOutStatus::cases())
            ->where('created_at', '>=', now()->subHours(self::SWEEP_HOURS))
            ->orderBy('id')
            ->each(function (CashOut $cashOut) use (&$created): void {
                if (FraudFlag::query()->where('dedupe_key', $this->fastCashOutKey($cashOut))->exists()) {
                    return;
                }

                try {
                    $created += $this->flagFastCashOut($cashOut->user_id, $cashOut, $cashOut->created_at ?? now(), 'sweep') === null ? 0 : 1;
                } catch (UniqueConstraintViolationException) {
                    return;
                }
            });

        return $created;
    }

    /**
     * Owner decision Q14, detection only: adjustments that ran without a
     * second approval on one user, by two or more staff members, whose
     * |amounts| sum over limits.adjustment_approval_over within 24 hours —
     * the per-requester limit (O3) can't see a split across staff. Returns
     * the number of new flags.
     */
    public function detectAdjustmentSplits(): int
    {
        $limit = (int) Settings::get('limits.adjustment_approval_over');
        $logs = DB::table('admin_logs')
            ->where('action', AdminAction::Adjustment->value)
            ->where('subject_type', (new User)->getMorphClass())
            ->whereNull('approved_by')
            ->where('created_at', '>=', now()->subHours(self::SWEEP_HOURS + self::SPLIT_WINDOW_HOURS))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'admin_user_id', 'subject_id', 'amount', 'created_at'])
            ->groupBy('subject_id');

        $created = 0;

        foreach ($logs as $userId => $rows) {
            $flagged = FraudFlag::query()->where('kind', FraudFlagKind::AdjustmentSplit)->where('user_id', (int) $userId)
                ->get()->flatMap(fn (FraudFlag $flag) => $flag->details['log_ids'] ?? [])->all();
            $rows = $rows->values();
            $start = 0;

            for ($end = 0; $end < $rows->count(); $end++) {
                $endAt = Carbon::parse((string) $rows[$end]->created_at);

                while (Carbon::parse((string) $rows[$start]->created_at)->lt($endAt->copy()->subHours(self::SPLIT_WINDOW_HOURS))) {
                    $start++;
                }

                $window = $rows->slice($start, $end - $start + 1)->values();
                $staff = $window->pluck('admin_user_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                $total = (int) $window->sum(fn (object $row) => abs((int) $row->amount));

                if (count($staff) < 2 || $total <= $limit) {
                    continue;
                }

                $logIds = $window->pluck('id')->map(fn ($id) => (int) $id)->all();
                $start = $end + 1;

                if (array_intersect($logIds, $flagged) !== []) {
                    continue;
                }

                try {
                    (new FraudFlag)->forceFill([
                        'kind' => FraudFlagKind::AdjustmentSplit,
                        'user_id' => (int) $userId,
                        'other_user_id' => null,
                        'details' => ['admin_user_ids' => $staff, 'total' => $total, 'log_ids' => $logIds, 'hours' => self::SPLIT_WINDOW_HOURS],
                        'status' => FraudFlagStatus::Open,
                        'dedupe_key' => FraudFlagKind::AdjustmentSplit->value.':'.$userId.':'.$logIds[0],
                    ])->save();
                    $created++;
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }
        }

        return $created;
    }

    /**
     * For a user already frozen or suspended, where no new freeze or
     * suspension can carry the flag. Lock order: users row → flag → wallet.
     */
    public function markActioned(AdminUser $staff, FraudFlag $flag, User $user, string $reason): FraudFlag
    {
        return DB::transaction(function () use ($staff, $flag, $user, $reason): FraudFlag {
            $this->gate->authorize($staff, AdminAbility::FraudManage);
            $user = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $flag = $this->lockFlag($staff, $flag->id);

            if ($flag->status !== FraudFlagStatus::Open) {
                throw new FraudFlagNotOpen;
            }

            if (! in_array($user->id, $flag->userIds(), true)) {
                throw ValidationException::withMessages(['user' => 'This flag does not name that user.']);
            }

            $frozen = (bool) Wallet::query()->whereKey($user->id)->lockForUpdate()->value('cash_out_frozen');

            if (! $frozen && $user->status !== UserStatus::Suspended) {
                throw new InvalidTransition($user->status->value, 'Freeze this user\'s cash-out or suspend them first.');
            }

            $this->review($staff, $flag, FraudFlagStatus::Actioned);
            $this->logger->write($staff, AdminAction::FraudAction, $flag, $reason,
                ['status' => FraudFlagStatus::Open->value],
                ['status' => FraudFlagStatus::Actioned->value, 'user' => $user->ulid, 'cash_out_frozen' => $frozen, 'user_status' => $user->status->value],
            );

            return $flag;
        }, 3);
    }

    /**
     * The flag a user page was opened from, when it is open and names the user.
     */
    public function openFlagFor(User $user, ?string $flagUlid): ?FraudFlag
    {
        return $this->openFlagNaming($user, $flagUlid);
    }

    public function freezeCashOut(AdminUser $staff, User $user, string $reason, ?string $flagUlid = null): User
    {
        return $this->setFrozen($staff, $user, true, $reason, $flagUlid);
    }

    /**
     * Also releases the user's cash-outs held by the freeze back to requested,
     * and queues their payouts after commit together with the resends a
     * freeze refused (processing with an unknown outcome).
     */
    public function unfreezeCashOut(AdminUser $staff, User $user, string $reason): User
    {
        return $this->setFrozen($staff, $user, false, $reason, null);
    }

    /**
     * Marks the user's open flag actioned, inside the caller's transaction.
     * A flag that is no longer open or does not name the user is left alone,
     * and so is any flag when the staff member may not manage fraud flags:
     * a suspension needs only users.suspend.
     */
    public function actionFlag(AdminUser $staff, User $user, ?string $flagUlid): ?FraudFlag
    {
        if (! $this->gate->allows($staff, AdminAbility::FraudManage)) {
            return null;
        }

        $flag = $this->openFlagNaming($user, $flagUlid, $staff);

        if ($flag === null) {
            return null;
        }

        $this->review($staff, $flag, FraudFlagStatus::Actioned);

        return $flag;
    }

    private function setFrozen(AdminUser $staff, User $user, bool $frozen, string $reason, ?string $flagUlid): User
    {
        [$user, $send] = DB::transaction(function () use ($staff, $user, $frozen, $reason, $flagUlid): array {
            $this->gate->authorize($staff, AdminAbility::FraudManage);
            $this->gate->assertNotSelf($staff, $user);
            $user = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $flag = $frozen ? $this->actionFlag($staff, $user, $flagUlid) : null;
            $counts = [];
            $released = collect();
            $resends = collect();

            // Lock order exception (0009 b): the cash-outs to release or resume are locked before the wallet.
            if (! $frozen) {
                $released = $this->cashOuts->releaseHeld($user, CashOutService::HELD_FROZEN);
                $counts['cash_outs_released'] = $released->count();
                $resends = CashOut::query()
                    ->where('user_id', $user->id)
                    ->where('status', CashOutStatus::Processing)
                    ->where('outcome_unknown', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $counts['cash_outs_resumed'] = $resends->count();
            }

            $this->wallets->setCashOutFrozen($user, $frozen, $staff, $reason);

            $this->logger->write($staff, $frozen ? AdminAction::CashOutFreeze : AdminAction::CashOutUnfreeze, $user, $reason,
                ['cash_out_frozen' => ! $frozen],
                ['cash_out_frozen' => $frozen] + $counts + ($flag === null ? [] : ['fraud_flag' => $flag->ulid]),
            );

            return [$user, [...$released->all(), ...$resends->all()]];
        }, 3);

        $this->cashOuts->dispatch($send);

        return $user;
    }

    /**
     * With a staff member, the flag row is locked by primary key and the
     * self-action guard checked before reading its status.
     */
    private function openFlagNaming(User $user, ?string $flagUlid, ?AdminUser $locking = null): ?FraudFlag
    {
        if ($flagUlid === null || $flagUlid === '') {
            return null;
        }

        $query = FraudFlag::query()->where('ulid', strtolower($flagUlid));

        if ($locking === null) {
            $flag = $query->first();
        } else {
            $id = $query->value('id');
            $flag = $id === null ? null : $this->lockFlag($locking, (int) $id);
        }

        return $flag?->status === FraudFlagStatus::Open && in_array($user->id, $flag->userIds(), true) ? $flag : null;
    }

    /**
     * The flag, when a cash-in was paid within the window before $at and the
     * user earned less than the cash-out's points as worker (task payouts)
     * after the newest such cash-in (owner decision D2).
     */
    private function flagFastCashOut(int $userId, CashOut $cashOut, CarbonInterface $at, string $source): ?FraudFlag
    {
        $hours = (int) Settings::get('fraud.fast_cash_out_hours');
        $cashIns = CashIn::query()
            ->where('user_id', $userId)
            ->where('status', CashInStatus::Paid)
            ->where('paid_at', '>=', $at->copy()->subHours($hours))
            ->where('paid_at', '<=', $at)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get(['id', 'ulid', 'paid_at']);

        if ($cashIns->isEmpty()) {
            return null;
        }

        $earned = (int) LedgerEntry::query()
            ->where('wallet_user_id', $userId)
            ->where('created_at', '>', $cashIns->last()->paid_at)
            ->where('created_at', '<=', $at)
            ->where('type', LedgerType::TaskPayout)
            ->sum('amount');

        if ($earned >= $cashOut->points) {
            return null;
        }

        $flag = new FraudFlag;
        $flag->forceFill([
            'kind' => FraudFlagKind::FastCashOut,
            'user_id' => $userId,
            'other_user_id' => null,
            'details' => [
                'cash_out_ulid' => $cashOut->ulid,
                'cash_in_ulids' => $cashIns->pluck('ulid')->all(),
                'hours' => $hours,
                'points' => $cashOut->points,
                'source' => $source,
            ],
            'status' => FraudFlagStatus::Open,
            'dedupe_key' => $this->fastCashOutKey($cashOut),
        ])->save();

        return $flag;
    }

    private function fastCashOutKey(CashOut $cashOut): string
    {
        return FraudFlagKind::FastCashOut->value.':'.$cashOut->id;
    }

    private function lockFlag(AdminUser $staff, int $id): FraudFlag
    {
        $flag = FraudFlag::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->gate->assertNotSelf($staff, $flag);

        return $flag;
    }

    private function review(AdminUser $staff, FraudFlag $flag, FraudFlagStatus $status): void
    {
        $flag->forceFill(['status' => $status, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();
    }
}
