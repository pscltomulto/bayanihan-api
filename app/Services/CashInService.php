<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\PaymentProviderUnavailable;
use App\Exceptions\Domain\PaymentsNotLive;
use App\Exceptions\Domain\TierTooLow;
use App\Models\CashIn;
use App\Models\User;
use App\Payments\PaymentGatewayManager;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Opens provider checkouts. It never credits points: a cash-in is paid only by
 * a verified webhook (golden rule 9). The row is committed before the
 * provider is called, so no lock is held across the network call.
 */
class CashInService
{
    public function __construct(
        private readonly CashInEligibility $eligibility,
        private readonly PaymentGatewayManager $gateways,
    ) {}

    /**
     * @return array{0: CashIn, 1: bool} the cash-in and whether it was created by this call
     *
     * @throws PaymentsNotLive|AccountSuspended|TierTooLow|IdempotencyConflict|LimitReached|PaymentProviderUnavailable
     */
    public function create(User $user, int $points, PayoutChannel $channel, string $key): array
    {
        if (! config('bayanihan.payments_live')) {
            throw new PaymentsNotLive;
        }

        $provider = PaymentProvider::from((string) config('bayanihan.payments.driver'));
        $gateway = $this->gateways->for($provider);

        [$cashIn, $created] = DB::transaction(function () use ($user, $points, $channel, $key, $provider): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($user->status !== UserStatus::Active) {
                throw new AccountSuspended;
            }

            if ($user->tier === Tier::PhoneVerified) {
                throw new TierTooLow('Complete your profile before buying points.');
            }

            $existing = CashIn::query()->where('user_id', $user->id)->where('request_key', $key)->first();

            if ($existing !== null) {
                if ($existing->points !== $points || $existing->channel !== $channel) {
                    throw new IdempotencyConflict;
                }

                return [$existing, false];
            }

            $maxPending = (int) Settings::get('limits.max_pending_cash_ins');

            if ($this->eligibility->pendingCount($user) >= $maxPending) {
                throw new LimitReached('max_pending_cash_ins', $maxPending, "You can have at most {$maxPending} unpaid checkouts. A cancelled or declined checkout counts until shortly after it expires.");
            }

            if ($this->eligibility->leftToday($user) < $points) {
                $dailyMax = (int) Settings::get('limits.cash_in_daily_max');

                throw new LimitReached('cash_in_daily_max', $dailyMax, "You can buy at most {$dailyMax} points a day.");
            }

            $cashIn = new CashIn;
            $cashIn->forceFill([
                'user_id' => $user->id,
                'points' => $points,
                'amount_charged_centavos' => 0,
                'provider' => $provider,
                'channel' => $channel,
                'status' => CashInStatus::Pending,
                'request_key' => $key,
                'expires_at' => now()->addMinutes((int) Settings::get('timers.cash_in_expiry_minutes')),
            ])->save();

            return [$cashIn, true];
        });

        if (! $created) {
            return [$cashIn, false];
        }

        try {
            $checkout = $gateway->createCheckout($cashIn);
        } catch (\Throwable $e) {
            // No checkout URL reached the user, so nothing can pay this row; a replay returns it as failed.
            CashIn::query()->whereKey($cashIn->id)->where('status', CashInStatus::Pending)->update([
                'status' => CashInStatus::Failed,
                'failure_reason' => $e instanceof PaymentProviderUnavailable ? 'provider_unavailable' : 'provider_error',
            ]);

            throw $e;
        }

        $expiresAt = $checkout->expiresAt->min($cashIn->expires_at);
        CashIn::query()->whereKey($cashIn->id)->update([
            'provider_ref' => $checkout->ref,
            'checkout_url' => $checkout->url,
            'amount_charged_centavos' => $checkout->amountChargedCentavos,
            'expires_at' => $expiresAt,
        ]);

        return [$cashIn->refresh(), true];
    }
}
