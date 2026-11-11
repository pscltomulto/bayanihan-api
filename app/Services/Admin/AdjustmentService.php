<?php

namespace App\Services\Admin;

use App\Enums\AdjustmentRequestStatus;
use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Enums\LedgerType;
use App\Exceptions\Domain\AdjustmentExpired;
use App\Exceptions\Domain\AdjustmentNeedsApprover;
use App\Exceptions\Domain\AdjustmentNotPending;
use App\Exceptions\Domain\AdjustmentRequesterInactive;
use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\AdjustmentRequest;
use App\Models\AdminUser;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletService;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Point adjustments from the console (decision 0008, Q17; owner decision O3).
 * The limit test counts |amount| plus what the same requester adjusted on the
 * same user in the last 24 hours (executed) and still has pending, so a split
 * can't stay under limits.adjustment_approval_over. Within the limit it runs
 * at once; over it, it waits as a pending request for a second staff member
 * until timers.adjustment_request_hours pass. With no other eligible approver
 * it runs at once, unless the user is linked to any staff row: then it is
 * refused.
 *
 * The ledger rows always carry the requester; the second staff member is the
 * log's approved_by. The caller's idempotency key is the request's key and
 * the ledger group's, so a repeated form post is a replay, never a second
 * request or a second payment.
 */
class AdjustmentService
{
    public const NO_ELIGIBLE_APPROVER = 'no_eligible_approver';

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly WalletService $wallets,
    ) {}

    /**
     * The pending request, or null when the adjustment ran at once.
     */
    public function request(AdminUser $staff, User $user, int $amount, string $reason, string $key): ?AdjustmentRequest
    {
        $key = strtolower($key);

        try {
            return $this->tryRequest($staff, $user, $amount, $reason, $key);
        } catch (UniqueConstraintViolationException) {
            // The same key committed meanwhile: the rerun answers it as a replay or a conflict.
            return $this->tryRequest($staff, $user, $amount, $reason, $key);
        }
    }

    public function approve(AdminUser $approver, AdjustmentRequest $request): AdjustmentRequest
    {
        return DB::transaction(function () use ($approver, $request): AdjustmentRequest {
            $this->gate->authorize($approver, AdminAbility::AdjustmentsApprove);
            $request = AdjustmentRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $user = User::withTrashed()->findOrFail($request->user_id);

            if ($approver->id === $request->requested_by) {
                throw new AdminSelfAction('You asked for this adjustment — another staff member must approve it.');
            }

            $this->gate->assertNotSelf($approver, $user);
            $this->assertPending($request);

            $requester = AdminUser::query()->findOrFail($request->requested_by);

            if (! $requester->active || ! $requester->role->can(AdminAbility::AdjustmentsRequest)) {
                throw new AdjustmentRequesterInactive;
            }

            $this->execute($requester, $user, $request->amount, $request->reason, $request->idempotency_key, $approver);

            $request->forceFill(['status' => AdjustmentRequestStatus::Executed, 'decided_by' => $approver->id, 'decided_at' => now()])->save();

            return $request;
        }, 3);
    }

    public function reject(AdminUser $staff, AdjustmentRequest $request, string $reason): AdjustmentRequest
    {
        return DB::transaction(function () use ($staff, $request, $reason): AdjustmentRequest {
            $this->gate->authorize($staff, AdminAbility::AdjustmentsApprove);
            $request = AdjustmentRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $user = User::withTrashed()->findOrFail($request->user_id);

            $this->gate->assertNotSelf($staff, $user);
            $this->assertPending($request);

            $request->forceFill(['status' => AdjustmentRequestStatus::Rejected, 'decided_by' => $staff->id, 'decided_at' => now()])->save();
            $this->logger->write($staff, AdminAction::AdjustmentReject, $user, $reason,
                ['status' => AdjustmentRequestStatus::Pending->value],
                ['status' => AdjustmentRequestStatus::Rejected->value, 'request' => $request->ulid],
                $request->amount,
            );

            return $request;
        }, 3);
    }

    /**
     * An active owner or admin with confirmed 2FA and a password of their
     * own, other than the requester and not linked to the target.
     */
    public function hasOtherApprover(AdminUser $staff, User $user): bool
    {
        $roles = array_values(array_filter(AdminRole::cases(), fn (AdminRole $role) => $role->can(AdminAbility::AdjustmentsApprove)));

        return AdminUser::query()
            ->where('active', true)
            ->whereIn('role', $roles)
            ->whereNotNull('two_factor_confirmed_at')
            ->whereNotNull('password_changed_at')
            ->whereKeyNot($staff->id)
            ->where(fn (Builder $query) => $query->whereNull('linked_user_id')->orWhere('linked_user_id', '!=', $user->id))
            ->exists();
    }

    /**
     * |amount| of the requester's adjustments to the user executed in the
     * last 24 hours, plus those still pending.
     */
    public function recentTotal(AdminUser $staff, User $user): int
    {
        $executed = LedgerEntry::query()
            ->where('wallet_user_id', $user->id)
            ->where('created_at', '>=', now()->subDay())
            ->where('type', LedgerType::Adjustment)
            ->where('admin_user_id', $staff->id)
            ->sum(DB::raw('ABS(amount)'));
        $pending = AdjustmentRequest::query()
            ->where('user_id', $user->id)
            ->where('requested_by', $staff->id)
            ->where('status', AdjustmentRequestStatus::Pending)
            ->where('expires_at', '>', now())
            ->sum(DB::raw('ABS(amount)'));

        return (int) $executed + (int) $pending;
    }

    public function linkedToStaff(User $user): bool
    {
        return AdminUser::query()->where('linked_user_id', $user->id)->exists();
    }

    public function canApprove(AdminUser $staff, AdjustmentRequest $request, User $user): bool
    {
        return $this->canDecide($staff, $request, $user) && $staff->id !== $request->requested_by;
    }

    public function canDecide(AdminUser $staff, AdjustmentRequest $request, User $user): bool
    {
        return $request->displayStatus() === AdjustmentRequestStatus::Pending
            && $this->gate->allows($staff, AdminAbility::AdjustmentsApprove)
            && ! $this->gate->isSelf($staff, $user);
    }

    public function approvalOver(): int
    {
        return (int) Settings::get('limits.adjustment_approval_over');
    }

    private function tryRequest(AdminUser $staff, User $user, int $amount, string $reason, string $key): ?AdjustmentRequest
    {
        return DB::transaction(function () use ($staff, $user, $amount, $reason, $key): ?AdjustmentRequest {
            $this->gate->authorize($staff, AdminAbility::AdjustmentsRequest);
            $this->gate->assertNotSelf($staff, $user);
            User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($amount === 0 || abs($amount) > WalletService::MAX_ADJUSTMENT || trim($reason) === '' || mb_strlen($reason) > 255) {
                throw new InvalidWalletOperation('An adjustment must be between 1 and '.WalletService::MAX_ADJUSTMENT.' points either way, with a reason of at most 255 characters.');
            }

            $existing = AdjustmentRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();

            if ($existing !== null) {
                $same = $existing->user_id === $user->id && $existing->amount === $amount && $existing->reason === $reason && $existing->requested_by === $staff->id;

                return $same ? $existing : throw new IdempotencyConflict;
            }

            if (LedgerEntry::query()->where('idempotency_key', WalletService::ADJUST_PREFIX.$key.':1')->exists()) {
                $this->execute($staff, $user, $amount, $reason, $key, null);

                return null;
            }

            $recent = $this->recentTotal($staff, $user);
            $overLimit = abs($amount) + $recent > $this->approvalOver();

            if (! $overLimit) {
                $this->execute($staff, $user, $amount, $reason, $key, null);

                return null;
            }

            if (! $this->hasOtherApprover($staff, $user)) {
                if ($this->linkedToStaff($user)) {
                    throw new AdjustmentNeedsApprover;
                }

                $this->execute($staff, $user, $amount, $reason, $key, null, ['second_approval' => self::NO_ELIGIBLE_APPROVER] + ($recent > 0 ? ['recent_24h' => $recent] : []));

                return null;
            }

            if ($amount < 0 && (Wallet::query()->whereKey($user->id)->value('available') ?? 0) < -$amount) {
                throw new InsufficientPoints;
            }

            $request = new AdjustmentRequest;
            $request->forceFill([
                'user_id' => $user->id,
                'amount' => $amount,
                'reason' => $reason,
                'requested_by' => $staff->id,
                'status' => AdjustmentRequestStatus::Pending,
                'idempotency_key' => $key,
                'expires_at' => now()->addHours((int) Settings::get('timers.adjustment_request_hours')),
            ])->save();

            $this->logger->write($staff, AdminAction::AdjustmentRequest, $user, $reason, [],
                ['status' => AdjustmentRequestStatus::Pending->value, 'request' => $request->ulid] + ($recent > 0 ? ['recent_24h' => $recent] : []),
                $amount,
            );

            return $request;
        }, 3);
    }

    /**
     * One adjustment group and its one log; a replayed group writes no second log.
     *
     * @param  array<string, mixed>  $note
     */
    private function execute(AdminUser $requester, User $user, int $amount, string $reason, string $key, ?AdminUser $approver, array $note = []): void
    {
        $group = $this->wallets->adjust($user, $amount, $requester, $reason, $key);

        if ($group->replayed) {
            return;
        }

        $balance = (int) $group->entries->firstWhere('wallet_user_id', $user->id)?->balance_after;

        $this->logger->write($requester, AdminAction::Adjustment, $user, $reason,
            ['available' => $balance - $amount],
            ['available' => $balance] + $note,
            $amount,
            $approver,
        );
    }

    private function assertPending(AdjustmentRequest $request): void
    {
        if ($request->isExpired()) {
            throw new AdjustmentExpired;
        }

        if ($request->status !== AdjustmentRequestStatus::Pending) {
            throw new AdjustmentNotPending;
        }
    }
}
