<?php

namespace App\Services;

use App\Enums\CashOutStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\CashOut;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Support\Settings;

/**
 * The one answer to "may this user cash out now, and if not, why". A freeze
 * is reported as under_review, never as fraud.
 */
class CashOutEligibility
{
    /**
     * @return array{allowed: bool, blocked_reason: string|null, min: int, max: int, fee: int, left_today: int}
     */
    public function summary(User $user, Wallet $wallet): array
    {
        $reason = $this->blockedReason($user, $wallet);

        return [
            'allowed' => $reason === null,
            'blocked_reason' => $reason,
            'min' => (int) Settings::get('fees.cash_out_min'),
            'max' => (int) Settings::get('limits.cash_out_max'),
            'fee' => (int) Settings::get('fees.cash_out_fee'),
            'left_today' => $this->leftToday($user),
        ];
    }

    public function blockedReason(User $user, Wallet $wallet): ?string
    {
        return match (true) {
            ! config('bayanihan.payments_live') => 'payments_not_live',
            $user->status !== UserStatus::Active => 'suspended',
            $user->tier !== Tier::IdVerified => 'tier_too_low',
            $user->reverify_required_at !== null => 'reverify_required',
            $wallet->cash_out_frozen => 'under_review',
            $this->leftToday($user) <= 0 => 'limit_reached',
            ! PayoutAccount::query()->where('user_id', $user->id)->exists() => 'no_payout_account',
            default => null,
        };
    }

    /**
     * Cash-outs still allowed today (Manila); a reversed one doesn't count (Q6).
     */
    public function leftToday(User $user): int
    {
        $today = CashOut::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc())
            ->where('status', '!=', CashOutStatus::Reversed)
            ->count();

        return max(0, (int) Settings::get('fees.cash_outs_per_day') - $today);
    }
}
