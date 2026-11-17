<?php

namespace App\Services;

use App\Enums\CashOutStatus;
use App\Enums\NotificationKind;
use App\Enums\PaymentProvider;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\CashOutFrozen;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\PaymentsNotLive;
use App\Exceptions\Domain\PayoutAccountCoolingDown;
use App\Exceptions\Domain\ReverifyRequired;
use App\Exceptions\Domain\TierTooLow;
use App\Jobs\ProcessCashOut;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Notifications\AccountNotice;
use App\Payments\PayoutResult;
use App\Services\Admin\FraudService;
use App\Support\LegalName;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cash-out requests and payouts. Lock order (0009): the user row, then the
 * cash-out row, then the wallet inside WalletService. The user lock serialises
 * two requests with different keys, so the per-day count cannot be raced.
 * No transaction is open while the provider is called.
 */
class CashOutService
{
    public const HELD_FROZEN = 'frozen';

    public const HELD_SUSPENDED = 'suspended';

    public const HELD_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const HELD_DORMANT_REVIEW = 'dormant_review';

    public const HELD_FRAUD_REVIEW = 'fraud_review';

    /** Holds that wait in the fraud and ID queues, not the failed-payouts queue (owner decision N2). */
    public const REVIEW_HOLDS = [self::HELD_FRAUD_REVIEW, self::HELD_DORMANT_REVIEW];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly CashOutEligibility $eligibility,
    ) {}

    /**
     * @return array{0: CashOut, 1: bool} the cash-out and whether it was created by this call
     *
     * @throws PaymentsNotLive|AccountSuspended|TierTooLow|ReverifyRequired|IdempotencyConflict|ValidationException|PayoutAccountCoolingDown|LimitReached|CashOutFrozen|InsufficientPoints
     */
    public function request(User $user, int $points, string $accountUlid, string $key): array
    {
        if (! config('bayanihan.payments_live')) {
            throw new PaymentsNotLive;
        }

        $provider = PaymentProvider::from((string) config('bayanihan.payments.driver'));

        [$cashOut, $created] = DB::transaction(function () use ($user, $points, $accountUlid, $key, $provider): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $existing = CashOut::query()->where('user_id', $user->id)->where('request_key', $key)->first();

            if ($existing !== null) {
                $existingAccount = PayoutAccount::withTrashed()->whereKey($existing->payout_account_id)->value('ulid');

                if ($existing->points !== $points || $existingAccount !== $accountUlid) {
                    throw new IdempotencyConflict;
                }

                return [$existing, false];
            }

            if ($user->status !== UserStatus::Active) {
                throw new AccountSuspended;
            }

            if ($user->tier !== Tier::IdVerified) {
                throw new TierTooLow('Verify your ID before cashing out.');
            }

            if ($user->reverify_required_at !== null) {
                throw new ReverifyRequired;
            }

            $account = $this->usableAccount($user, $accountUlid);

            $perDay = (int) Settings::get('fees.cash_outs_per_day');

            if ($this->eligibility->leftToday($user) <= 0) {
                throw new LimitReached('cash_outs_per_day', $perDay, $perDay === 1 ? 'You can cash out once a day.' : "You can cash out {$perDay} times a day.");
            }

            $fee = (int) Settings::get('fees.cash_out_fee');

            $cashOut = new CashOut;
            $cashOut->forceFill([
                'user_id' => $user->id,
                'payout_account_id' => $account->id,
                'channel' => $account->channel,
                'account_number' => $account->account_number,
                'account_name' => (string) $user->legal_name,
                'points' => $points,
                'fee' => $fee,
                'net_amount' => $points - $fee,
                'provider' => $provider,
                'status' => CashOutStatus::Requested,
                'request_key' => $key,
            ])->save();

            $this->wallets->debitCashOut($cashOut);
            // Resolved here: FraudService depends on this service.
            app(FraudService::class)->checkFastCashOut($user, $cashOut);

            return [$cashOut->refresh(), true];
        }, 3);

        // A replay re-queues a payout whose first dispatch was lost; the job is unique per cash-out.
        if ($cashOut->status === CashOutStatus::Requested) {
            try {
                ProcessCashOut::dispatch($cashOut);
            } catch (Throwable $e) {
                // The debit is committed; DispatchRequestedCashOuts queues it later.
                report($e);
            }
        }

        return [$cashOut, $created];
    }

    /**
     * Takes a requested cash-out to processing, or picks up a processing one
     * whose last send had an unknown outcome, for a resend with the same key.
     * The claim itself marks the outcome unknown, so a worker that dies before
     * recording the result leaves it for the next delivery to resend; a claim
     * younger than the job timeout may still be sending, so it is left alone.
     * A suspended, closed or deleted user, a user marked for dormant review,
     * or a frozen wallet, holds a requested cash-out instead. Null: nothing
     * to send.
     */
    public function claim(CashOut $cashOut): ?CashOut
    {
        return DB::transaction(function () use ($cashOut): ?CashOut {
            $user = User::withTrashed()->whereKey($cashOut->user_id)->lockForUpdate()->firstOrFail();
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();
            $resend = $cashOut->status === CashOutStatus::Processing && $cashOut->outcome_unknown
                && ($cashOut->attempted_at === null || $cashOut->attempted_at->lte(now()->subSeconds(ProcessCashOut::TIMEOUT_SECONDS)));

            if (! $resend && $cashOut->status !== CashOutStatus::Requested) {
                return null;
            }

            // A resend may already have been paid, so it is never held (held can be refunded).
            if (! $resend && ($user->trashed() || $user->status !== UserStatus::Active)) {
                $cashOut->forceFill(['status' => CashOutStatus::Held, 'held_reason' => self::HELD_SUSPENDED])->save();

                return null;
            }

            // Owner decision O6: only staff release a dormant account's cash-out (9b console).
            if (! $resend && $user->dormant_review_required_at !== null) {
                $cashOut->forceFill(['status' => CashOutStatus::Held, 'held_reason' => self::HELD_DORMANT_REVIEW])->save();

                return null;
            }

            try {
                $this->wallets->lockForPayout($cashOut);
            } catch (CashOutFrozen) {
                if (! $resend) {
                    $cashOut->forceFill(['status' => CashOutStatus::Held, 'held_reason' => self::HELD_FROZEN])->save();
                }

                return null;
            }

            $cashOut->forceFill(['status' => CashOutStatus::Processing, 'attempted_at' => now(), 'outcome_unknown' => true, 'gave_up_at' => null])->save();

            return $cashOut;
        }, 3);
    }

    /**
     * A requested cash-out whose stored provider cannot be used here goes held,
     * so it is not queued again every few minutes; a resend stays processing
     * because it may have been paid.
     */
    public function holdUnsendable(CashOut $cashOut): CashOut
    {
        return DB::transaction(function () use ($cashOut): CashOut {
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if ($cashOut->status === CashOutStatus::Requested) {
                $cashOut->forceFill(['status' => CashOutStatus::Held, 'held_reason' => self::HELD_PROVIDER_UNAVAILABLE])->save();
            }

            return $cashOut;
        }, 3);
    }

    /**
     * Back to requested, the user's cash-outs held for $heldReason, inside the
     * caller's transaction and before it locks the wallet. The caller queues
     * the returned cash-outs after its transaction returns.
     *
     * @return Collection<int, CashOut>
     */
    public function releaseHeld(User $user, string $heldReason): Collection
    {
        $held = CashOut::query()
            ->where('user_id', $user->id)
            ->where('status', CashOutStatus::Held)
            ->where('held_reason', $heldReason)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($held as $cashOut) {
            $cashOut->forceFill(['status' => CashOutStatus::Requested, 'held_reason' => null])->save();
        }

        return $held;
    }

    /**
     * Queues payouts after the transaction that released them returned; a
     * lost dispatch is picked up by DispatchRequestedCashOuts (or staff).
     *
     * @param  iterable<CashOut>  $cashOuts
     */
    public function dispatch(iterable $cashOuts): void
    {
        foreach ($cashOuts as $cashOut) {
            try {
                ProcessCashOut::dispatch($cashOut);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * The provider's idempotency key: attempt changes only after a definite
     * failure, so a resend after an unknown outcome cannot pay twice.
     */
    public function payoutKey(CashOut $cashOut): string
    {
        return "payout:{$cashOut->ulid}:{$cashOut->attempt}";
    }

    public function recordResult(CashOut $cashOut, PayoutResult $result): void
    {
        match ($result->status) {
            'paid' => $this->complete($cashOut, $result->ref),
            'accepted' => $this->accept($cashOut, $result->ref),
            'failed' => $this->fail($cashOut, $result->failureCode),
            default => $this->markOutcomeUnknown($cashOut),
        };
    }

    public function markOutcomeUnknown(CashOut $cashOut): void
    {
        CashOut::query()->whereKey($cashOut->id)->where('status', CashOutStatus::Processing)->update(['outcome_unknown' => true]);
    }

    /**
     * The payout went out: processing or failed (a late paid event) → paid,
     * and the completion group in the same transaction. False when the
     * cash-out was not in one of those states.
     */
    public function complete(CashOut $cashOut, ?string $ref = null, ?CarbonInterface $paidAt = null): bool
    {
        return DB::transaction(function () use ($cashOut, $ref, $paidAt): bool {
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if (! in_array($cashOut->status, [CashOutStatus::Processing, CashOutStatus::Failed], true)) {
                return false;
            }

            $cashOut->forceFill([
                'status' => CashOutStatus::Paid,
                'paid_at' => $paidAt ?? now(),
                'provider_ref' => $ref ?? $cashOut->provider_ref,
                'outcome_unknown' => false,
                'gave_up_at' => null,
                'failure_reason' => null,
            ])->save();
            $this->wallets->completeCashOut($cashOut);

            if ($ref !== null) {
                $this->processWaitingEvents($cashOut, $ref);
            }

            $this->notify($cashOut, NotificationKind::CashOutPaid, 'Cash-out sent',
                "₱{$cashOut->net_amount} was sent to your {$cashOut->channel->label()} account ending in ".substr($cashOut->account_number, -4).'.');

            return true;
        }, 3);
    }

    /**
     * A definite failure: the points stay pending for staff or the auto-refund,
     * and the next send uses a new provider key.
     */
    public function fail(CashOut $cashOut, ?string $code): bool
    {
        return DB::transaction(function () use ($cashOut, $code): bool {
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if ($cashOut->status !== CashOutStatus::Processing) {
                return false;
            }

            $cashOut->forceFill([
                'status' => CashOutStatus::Failed,
                'failed_at' => now(),
                'failure_reason' => $code !== null && preg_match('/\A[a-z0-9_]{1,64}\z/', $code) === 1 ? $code : 'payout_failed',
                'attempt' => $cashOut->attempt + 1,
                'outcome_unknown' => false,
                'gave_up_at' => null,
            ])->save();

            return true;
        }, 3);
    }

    /**
     * The auto-refund (0009 Q8): a cash-out still failed since $failedBefore
     * or earlier → reversed, its points back to available.
     */
    public function refundFailed(CashOut $cashOut, CarbonInterface $failedBefore): bool
    {
        return DB::transaction(function () use ($cashOut, $failedBefore): bool {
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if ($cashOut->status !== CashOutStatus::Failed || $cashOut->failed_at === null || $cashOut->failed_at->greaterThan($failedBefore)) {
                return false;
            }

            $this->reverse($cashOut);

            return true;
        }, 3);
    }

    /**
     * A staff refund (9b console): a failed, held or not yet claimed
     * requested cash-out → reversed, its points back to available. False
     * in any other state.
     */
    public function refund(CashOut $cashOut): bool
    {
        return DB::transaction(function () use ($cashOut): bool {
            $cashOut = CashOut::query()->whereKey($cashOut->id)->lockForUpdate()->firstOrFail();

            if (! in_array($cashOut->status, [CashOutStatus::Failed, CashOutStatus::Held, CashOutStatus::Requested], true)) {
                return false;
            }

            $this->reverse($cashOut);

            return true;
        }, 3);
    }

    private function accept(CashOut $cashOut, ?string $ref): void
    {
        if ($ref === null) {
            $this->markOutcomeUnknown($cashOut);

            return;
        }

        $stored = CashOut::query()->whereKey($cashOut->id)->where('status', CashOutStatus::Processing)
            ->update(['provider_ref' => $ref, 'outcome_unknown' => false]);

        if ($stored > 0) {
            $this->processWaitingEvents($cashOut, $ref);
        }
    }

    /**
     * Payout events that arrived before the ref was stored, including ones the
     * sweeper gave up on, are reopened with fresh attempts and processed after
     * commit, so one that throws now stays in the sweeper's range. The reopen
     * waits for the commit because the webhook row locks before the cash-out.
     */
    private function processWaitingEvents(CashOut $cashOut, string $ref): void
    {
        DB::afterCommit(function () use ($cashOut, $ref): void {
            $waiting = fn (Builder $query) => $query->whereNull('processed_at')->orWhere('error', PaymentWebhookService::UNKNOWN_REF);

            PaymentWebhook::query()
                ->where('provider', $cashOut->provider)
                ->where('event_ref', $ref)
                ->where('event_type', 'like', 'payout.%')
                ->where($waiting)
                ->orderBy('id')
                ->get()
                ->each(function (PaymentWebhook $webhook) use ($waiting): void {
                    $reopened = PaymentWebhook::query()->whereKey($webhook->id)->where($waiting)
                        ->update(['processed_at' => null, 'attempts' => 0]);

                    if ($reopened === 0) {
                        return;
                    }

                    try {
                        ProcessPaymentWebhook::dispatch($webhook);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
        });
    }

    private function reverse(CashOut $cashOut): void
    {
        $cashOut->forceFill(['status' => CashOutStatus::Reversed, 'reversed_at' => now()])->save();
        $this->wallets->reverseCashOut($cashOut);

        $this->notify($cashOut, NotificationKind::CashOutFailed, 'Cash-out refunded',
            "We could not send your cash-out to your {$cashOut->channel->label()} account, so your {$cashOut->points} points are back in your wallet.");
    }

    private function notify(CashOut $cashOut, NotificationKind $kind, string $title, string $body): void
    {
        /** @var User $user */
        $user = $cashOut->user;
        $user->notify(new AccountNotice($kind, $title, $body));
    }

    /**
     * @throws ValidationException|PayoutAccountCoolingDown
     */
    private function usableAccount(User $user, string $accountUlid): PayoutAccount
    {
        $account = PayoutAccount::query()->where('user_id', $user->id)->where('ulid', $accountUlid)->first();

        if ($account === null) {
            throw ValidationException::withMessages(['payout_account' => 'Choose one of your payout accounts.']);
        }

        if (! LegalName::same($account->account_name, (string) $user->legal_name)) {
            throw ValidationException::withMessages(['payout_account' => 'Add this account again in your verified name.']);
        }

        $availableAt = $account->created_at?->copy()->addHours((int) Settings::get('timers.payout_account_cooldown_hours'));

        if ($availableAt !== null && $availableAt->isFuture()) {
            throw new PayoutAccountCoolingDown($availableAt->toIso8601ZuluString());
        }

        return $account;
    }
}
