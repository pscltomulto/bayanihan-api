<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\CashOutStatus;
use App\Enums\FraudFlagKind;
use App\Enums\FraudFlagStatus;
use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\CashOutNotRefundableYet;
use App\Exceptions\Domain\CashOutNotRetryable;
use App\Exceptions\Domain\CashOutNotRetryableYet;
use App\Exceptions\Domain\InvalidTransition;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\AdminUser;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\PaymentWebhook;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CashOutService;
use App\Services\WalletService;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Staff payout tools (decision 0009 Q8, Q16, #48, #49). Lock order: the
 * user row, then the cash-out rows (ascending id after the one acted on),
 * then the wallet inside WalletService. Payouts and webhook reprocessing are
 * queued only after the transaction commits.
 */
class PayoutAdminService
{
    public const RESEND_AFTER_MINUTES = 30;

    /** The provider may still report a just-failed payout paid; until then staff may not retry or refund it. */
    public const FAILURE_WAIT_MINUTES = 30;

    public const RELEASABLE = [CashOutService::HELD_PROVIDER_UNAVAILABLE, CashOutService::HELD_DORMANT_REVIEW];

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly WalletService $wallets,
        private readonly CashOutService $cashOuts,
    ) {}

    public function canRetry(CashOut $cashOut): bool
    {
        return ($this->isRetryableFailure($cashOut) && $this->retryNotBefore($cashOut) === null) || $this->isResend($cashOut);
    }

    public function retryNotBefore(CashOut $cashOut): ?CarbonInterface
    {
        return $this->isRetryableFailure($cashOut) ? $this->waitAfterFailure($cashOut) : null;
    }

    public function canRefund(CashOut $cashOut): bool
    {
        return in_array($cashOut->status, [CashOutStatus::Failed, CashOutStatus::Held], true) && $this->refundNotBefore($cashOut) === null;
    }

    /** Keyed on failed_at whatever the status: the failed attempt's late paid event may still come. */
    public function refundNotBefore(CashOut $cashOut): ?CarbonInterface
    {
        return in_array($cashOut->status, [CashOutStatus::Failed, CashOutStatus::Held], true) ? $this->waitAfterFailure($cashOut) : null;
    }

    public function canRelease(CashOut $cashOut): bool
    {
        return $this->releasable(new Collection([$cashOut]))[$cashOut->id];
    }

    /**
     * canRelease for a page of cash-outs, its fraud_review rows' flags and
     * wallets read in two queries.
     *
     * @param  Collection<int, CashOut>  $cashOuts
     * @return array<int, bool> keyed by cash-out id
     */
    public function releasable(Collection $cashOuts): array
    {
        $review = $cashOuts->filter(fn (CashOut $cashOut): bool => $cashOut->status === CashOutStatus::Held && $cashOut->held_reason === CashOutService::HELD_FRAUD_REVIEW);
        $openFlags = $review->isEmpty() ? [] : FraudFlag::query()
            ->whereIn('dedupe_key', $review->map(fn (CashOut $cashOut): string => $this->fastCashOutDedupeKey($cashOut))->all())
            ->where('status', FraudFlagStatus::Open)
            ->pluck('dedupe_key')
            ->flip()
            ->all();
        $frozen = $review->isEmpty() ? [] : Wallet::query()
            ->whereKey($review->pluck('user_id')->unique()->values()->all())
            ->where('cash_out_frozen', true)
            ->pluck('user_id')
            ->flip()
            ->all();

        return $cashOuts->mapWithKeys(fn (CashOut $cashOut): array => [$cashOut->id => match (true) {
            $cashOut->status !== CashOutStatus::Held => false,
            $cashOut->held_reason === CashOutService::HELD_FRAUD_REVIEW => ! isset($openFlags[$this->fastCashOutDedupeKey($cashOut)]) && ! isset($frozen[$cashOut->user_id]),
            default => in_array($cashOut->held_reason, self::RELEASABLE, true),
        }])->all();
    }

    public function canReprocess(CashOut $cashOut): bool
    {
        return $cashOut->status === CashOutStatus::Processing && $cashOut->provider_ref !== null;
    }

    /**
     * A definite failure under the retry limit goes back to requested and is
     * sent with a new key (fail() already moved the attempt); an unknown
     * outcome left alone for RESEND_AFTER_MINUTES is resent with the same key.
     *
     * @throws AuthorizationException|AdminSelfAction|CashOutNotRetryable|CashOutNotRetryableYet|CashOutFrozen
     */
    public function retry(AdminUser $staff, CashOut $cashOut, string $reason): CashOut
    {
        $cashOut = DB::transaction(function () use ($staff, $cashOut, $reason): CashOut {
            $cashOut = $this->lock($staff, $cashOut)[1];
            $notBefore = $this->retryNotBefore($cashOut);

            if ($notBefore !== null) {
                throw new CashOutNotRetryableYet($notBefore->toIso8601ZuluString());
            }

            if (! $this->canRetry($cashOut)) {
                throw new CashOutNotRetryable;
            }

            $this->wallets->lockForPayout($cashOut);
            $before = $this->attemptState($cashOut);

            if ($cashOut->status === CashOutStatus::Failed) {
                // The old attempt's late events must not settle the new one: unmatched, they surface as unknown_ref for staff.
                $before += $cashOut->provider_ref === null ? [] : ['provider_ref' => $cashOut->provider_ref];
                $cashOut->forceFill(['status' => CashOutStatus::Requested, 'retry_count' => $cashOut->retry_count + 1, 'provider_ref' => null])->save();
            }

            $this->logger->write($staff, AdminAction::PayoutRetry, $cashOut, $reason, $before, $this->attemptState($cashOut));

            return $cashOut;
        }, 3);

        $this->cashOuts->dispatch([$cashOut]);

        return $cashOut;
    }

    /**
     * A dormant_review hold takes the user's other dormant_review holds and
     * requested cash-outs with it and clears the mark (O6, O9).
     *
     * @throws AuthorizationException|AdminSelfAction|CashOutNotRefundableYet|InvalidTransition
     */
    public function refund(AdminUser $staff, CashOut $cashOut, string $reason): CashOut
    {
        return DB::transaction(function () use ($staff, $cashOut, $reason): CashOut {
            [$user, $cashOut] = $this->lock($staff, $cashOut);

            if (! in_array($cashOut->status, [CashOutStatus::Failed, CashOutStatus::Held], true)) {
                throw new InvalidTransition($cashOut->status->value, 'Only a failed or held payout can be refunded.');
            }

            $targets = $this->withDormantSiblings($user, $cashOut);
            $notBefore = $targets->map(fn (CashOut $target): ?CarbonInterface => $this->waitAfterFailure($target))
                ->filter()
                ->sortBy(fn (CarbonInterface $at): int => $at->getTimestamp())
                ->last();

            if ($notBefore !== null) {
                throw new CashOutNotRefundableYet($notBefore->toIso8601ZuluString());
            }

            foreach ($targets as $target) {
                $before = ['status' => $target->status->value] + ($target->held_reason === null ? [] : ['held_reason' => $target->held_reason]);
                $flag = $target->held_reason === CashOutService::HELD_FRAUD_REVIEW ? $this->actionOpenFlag($staff, $target) : null;
                $this->cashOuts->refund($target);
                $this->logger->write($staff, AdminAction::PayoutRefund, $target, $reason, $before,
                    ['status' => CashOutStatus::Reversed->value] + ($flag === null ? [] : ['fraud_flag' => $flag->ulid]), $target->points);
            }

            return $cashOut->refresh();
        }, 3);
    }

    /**
     * A dormant_review release takes the user's other dormant_review holds and
     * requested cash-outs with it and clears the mark first, or the claim
     * would hold them again.
     *
     * @throws AuthorizationException|AdminSelfAction|InvalidTransition|CashOutFrozen
     */
    public function release(AdminUser $staff, CashOut $cashOut, string $reason): CashOut
    {
        $released = DB::transaction(function () use ($staff, $cashOut, $reason): Collection {
            [$user, $cashOut] = $this->lock($staff, $cashOut);

            $fraudReview = $cashOut->status === CashOutStatus::Held && $cashOut->held_reason === CashOutService::HELD_FRAUD_REVIEW;

            if (! $fraudReview && ! $this->canRelease($cashOut)) {
                throw new InvalidTransition($cashOut->status->value, 'Only a payout held because the provider was unavailable, for a dormant account review, or for a reviewed fast cash-out can be released.');
            }

            if ($fraudReview && $this->fastCashOutFlagOpen($cashOut)) {
                throw new InvalidTransition($cashOut->status->value, 'Its fast cash-out flag is still open: clear the flag to send this payout.');
            }

            // A dormant release leaves a frozen wallet to the claim, which holds the payout again as frozen.
            if ($cashOut->held_reason !== CashOutService::HELD_DORMANT_REVIEW) {
                $this->wallets->lockForPayout($cashOut);
            }

            $targets = $this->withDormantSiblings($user, $cashOut);

            foreach ($targets as $target) {
                $before = ['status' => $target->status->value] + ($target->held_reason === null ? [] : ['held_reason' => $target->held_reason]);
                $after = ['status' => CashOutStatus::Requested->value] + ($target->status === CashOutStatus::Requested ? ['dispatched' => true] : []);
                $target->forceFill(['status' => CashOutStatus::Requested, 'held_reason' => null])->save();
                $this->logger->write($staff, AdminAction::PayoutRelease, $target, $reason, $before, $after);
            }

            return $targets;
        }, 3);

        $this->cashOuts->dispatch($released);

        return $released->firstWhere('id', $cashOut->id) ?? $cashOut;
    }

    /**
     * Reopens the never-applied payout events of the cash-out's current ref
     * and processes them after commit; returns how many. The webhook rows
     * lock before the cash-out, as when an event is processed.
     *
     * @throws AuthorizationException|AdminSelfAction|InvalidTransition
     */
    public function reprocessEvents(AdminUser $staff, CashOut $cashOut, string $reason): int
    {
        $this->gate->authorize($staff, AdminAbility::PayoutsManage);
        $this->assertNotSelf($staff, $cashOut);
        $ref = $cashOut->fresh()?->provider_ref;

        [$cashOut, $events] = DB::transaction(function () use ($staff, $cashOut, $reason, $ref): array {
            $events = $ref === null ? new Collection : $this->unappliedPayoutEvents($cashOut, $ref)->lockForUpdate()->get();
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if (! $this->canReprocess($cashOut) || $cashOut->provider_ref !== $ref) {
                throw new InvalidTransition($cashOut->status->value, 'Only a payout the provider accepted and that is still processing has events to reprocess.');
            }

            if ($events->isNotEmpty()) {
                PaymentWebhook::query()->whereKey($events->modelKeys())->update(['processed_at' => null, 'attempts' => 0]);
                $this->logger->write($staff, AdminAction::PayoutReprocess, $cashOut, $reason, [], ['provider_ref' => $ref, 'events' => $events->count()]);
            }

            return [$cashOut, $events];
        }, 3);

        foreach ($events as $webhook) {
            try {
                ProcessPaymentWebhook::dispatch($webhook);
            } catch (Throwable $e) {
                // Reopened and unprocessed: the webhook sweeper picks it up.
                report($e);
            }
        }

        return $events->count();
    }

    /**
     * @return array{0: User, 1: CashOut}
     *
     * @throws AuthorizationException|AdminSelfAction
     */
    private function lock(AdminUser $staff, CashOut $cashOut): array
    {
        $this->gate->authorize($staff, AdminAbility::PayoutsManage);
        $user = User::withTrashed()->whereKey($cashOut->user_id)->lockForUpdate()->firstOrFail();
        $this->gate->assertNotSelf($staff, $user);

        return [$user, CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail()];
    }

    private function assertNotSelf(AdminUser $staff, CashOut $cashOut): void
    {
        $this->gate->assertNotSelf($staff, User::withTrashed()->findOrFail($cashOut->user_id));
    }

    /**
     * The cash-out, or for a dormant_review hold every dormant_review hold and
     * requested cash-out of the user, after clearing the user's mark.
     *
     * @return Collection<int, CashOut>
     */
    private function withDormantSiblings(User $user, CashOut $cashOut): Collection
    {
        if ($cashOut->status !== CashOutStatus::Held || $cashOut->held_reason !== CashOutService::HELD_DORMANT_REVIEW) {
            return new Collection([$cashOut]);
        }

        $user->forceFill(['dormant_review_required_at' => null])->save();

        // Requested ones not yet claimed go too: once the mark is cleared the claim would send them (O9).
        $siblings = CashOut::query()
            ->where('user_id', $user->id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $held) => $held->where('status', CashOutStatus::Held)->where('held_reason', CashOutService::HELD_DORMANT_REVIEW))
                ->orWhere('status', CashOutStatus::Requested))
            ->whereKeyNot($cashOut->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return (new Collection([$cashOut]))->merge($siblings)->sortBy('id')->values();
    }

    /**
     * Owner decision N1: a fraud_review hold is released by clearing its flag;
     * staff release it only once the flag was actioned (a freeze or a
     * suspension) and the wallet is unfrozen. Locked after the cash-out (0009
     * lock exception a).
     */
    private function fastCashOutFlagOpen(CashOut $cashOut): bool
    {
        return FraudFlag::query()->where('dedupe_key', $this->fastCashOutDedupeKey($cashOut))->lockForUpdate()->value('status') === FraudFlagStatus::Open;
    }

    private function fastCashOutDedupeKey(CashOut $cashOut): string
    {
        return FraudFlagKind::FastCashOut->value.':'.$cashOut->id;
    }

    /**
     * CR-L1: a refunded fraud_review hold closes its open flag, as a freeze
     * from the flag would. Locked after the cash-out, as clear() does.
     */
    private function actionOpenFlag(AdminUser $staff, CashOut $cashOut): ?FraudFlag
    {
        $flag = FraudFlag::query()->where('dedupe_key', $this->fastCashOutDedupeKey($cashOut))->lockForUpdate()->first();

        if ($flag?->status !== FraudFlagStatus::Open) {
            return null;
        }

        $flag->forceFill(['status' => FraudFlagStatus::Actioned, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();

        return $flag;
    }

    private function isRetryableFailure(CashOut $cashOut): bool
    {
        return $cashOut->status === CashOutStatus::Failed && $cashOut->retry_count < (int) Settings::get('limits.payout_max_retries');
    }

    private function waitAfterFailure(CashOut $cashOut): ?CarbonInterface
    {
        $at = $cashOut->failed_at?->copy()->addMinutes(self::FAILURE_WAIT_MINUTES);

        return $at !== null && $at->isFuture() ? $at : null;
    }

    private function isResend(CashOut $cashOut): bool
    {
        return $cashOut->status === CashOutStatus::Processing
            && $cashOut->outcome_unknown
            && $cashOut->attempted_at !== null
            && $cashOut->attempted_at->lte(now()->subMinutes(self::RESEND_AFTER_MINUTES));
    }

    /**
     * @return array{status: string, attempt: int, retry_count: int}
     */
    private function attemptState(CashOut $cashOut): array
    {
        return ['status' => $cashOut->status->value, 'attempt' => $cashOut->attempt, 'retry_count' => $cashOut->retry_count];
    }

    /**
     * @return Builder<PaymentWebhook>
     */
    private function unappliedPayoutEvents(CashOut $cashOut, string $ref): Builder
    {
        return PaymentWebhook::query()
            ->where('provider', $cashOut->provider)
            ->where('event_ref', $ref)
            ->where('event_type', 'like', 'payout.%')
            ->where(fn (Builder $query) => $query->whereNull('processed_at')->orWhereNotNull('error'))
            ->orderBy('id');
    }
}
