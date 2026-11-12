<?php

namespace App\Services;

use App\Enums\CashOutStatus;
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
use App\Models\CashOut;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash-out requests. Lock order (0009): the user row, then the new cash-out
 * row, then the wallet inside WalletService. The user lock serialises two
 * requests with different keys, so the per-day count cannot be raced.
 */
class CashOutService
{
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

        [$cashOut, $created] = DB::transaction(function () use ($user, $points, $accountUlid, $key): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($user->status !== UserStatus::Active) {
                throw new AccountSuspended;
            }

            if ($user->tier !== Tier::IdVerified) {
                throw new TierTooLow('Verify your ID before cashing out.');
            }

            if ($user->reverify_required_at !== null) {
                throw new ReverifyRequired;
            }

            $existing = CashOut::query()->where('user_id', $user->id)->where('request_key', $key)->first();

            if ($existing !== null) {
                $existingAccount = PayoutAccount::withTrashed()->whereKey($existing->payout_account_id)->value('ulid');

                if ($existing->points !== $points || $existingAccount !== $accountUlid) {
                    throw new IdempotencyConflict;
                }

                return [$existing, false];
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
                'status' => CashOutStatus::Requested,
                'request_key' => $key,
            ])->save();

            $this->wallets->debitCashOut($cashOut);

            return [$cashOut->refresh(), true];
        }, 3);

        if ($created) {
            ProcessCashOut::dispatch($cashOut);
        }

        return [$cashOut, $created];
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

        if ($this->normalizedName($account->account_name) !== $this->normalizedName((string) $user->legal_name)) {
            throw ValidationException::withMessages(['payout_account' => 'Add this account again in your verified name.']);
        }

        $availableAt = $account->created_at?->copy()->addHours((int) Settings::get('timers.payout_account_cooldown_hours'));

        if ($availableAt !== null && $availableAt->isFuture()) {
            throw new PayoutAccountCoolingDown($availableAt->toIso8601ZuluString());
        }

        return $account;
    }

    private function normalizedName(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }
}
