<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\CashOutStatus;
use App\Enums\FraudFlagKind;
use App\Enums\FraudFlagStatus;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Exceptions\Domain\FraudFlagNotOpen;
use App\Exceptions\Domain\InvalidTransition;
use App\Jobs\ProcessCashOut;
use App\Models\AdminUser;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CashOutService;
use App\Services\WalletService;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fraud flags (decision 0008, Q19): the pair-trading rule the daily job runs,
 * and the staff review — clear a flag, or freeze and unfreeze a user's
 * cash-out. A freeze (or a suspension) taken from an open flag marks it
 * actioned in the same transaction. The fast cash-in → cash-out rule ships
 * with Phase 9.
 */
class FraudService
{
    public const TARGET_HOURS = 48;

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly WalletService $wallets,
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

    public function clear(AdminUser $staff, FraudFlag $flag, string $reason): FraudFlag
    {
        return DB::transaction(function () use ($staff, $flag, $reason): FraudFlag {
            $this->gate->authorize($staff, AdminAbility::FraudManage);
            $flag = $this->lockFlag($staff, $flag->id);

            if ($flag->status !== FraudFlagStatus::Open) {
                throw new FraudFlagNotOpen;
            }

            $this->review($staff, $flag, FraudFlagStatus::Cleared);
            $this->logger->write($staff, AdminAction::FraudClear, $flag, $reason,
                ['status' => FraudFlagStatus::Open->value],
                ['status' => FraudFlagStatus::Cleared->value],
            );

            return $flag;
        }, 3);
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
        return DB::transaction(function () use ($staff, $user, $frozen, $reason, $flagUlid): User {
            $this->gate->authorize($staff, AdminAbility::FraudManage);
            $this->gate->assertNotSelf($staff, $user);

            $flag = $frozen ? $this->actionFlag($staff, $user, $flagUlid) : null;
            // Lock order exception (0009 b): the cash-outs to resume are locked before the wallet.
            $resume = $frozen ? collect() : CashOut::query()
                ->where('user_id', $user->id)
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $held) => $held->where('status', CashOutStatus::Held)->where('held_reason', CashOutService::HELD_FROZEN))
                    ->orWhere(fn (Builder $unknown) => $unknown->where('status', CashOutStatus::Processing)->where('outcome_unknown', true)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $this->wallets->setCashOutFrozen($user, $frozen, $staff, $reason);

            foreach ($resume as $cashOut) {
                if ($cashOut->status === CashOutStatus::Held) {
                    $cashOut->forceFill(['status' => CashOutStatus::Requested, 'held_reason' => null])->save();
                }

                ProcessCashOut::dispatch($cashOut);
            }

            $this->logger->write($staff, $frozen ? AdminAction::CashOutFreeze : AdminAction::CashOutUnfreeze, $user, $reason,
                ['cash_out_frozen' => ! $frozen],
                ['cash_out_frozen' => $frozen] + ($flag === null ? [] : ['fraud_flag' => $flag->ulid]),
            );

            return $user;
        }, 3);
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
