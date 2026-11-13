<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Jobs\ExpireCashIns;
use App\Models\CashIn;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether the user may start a cash-in now, and the points left under the
 * Manila-day cap. Paid and pending checkouts count, and so does a failed or
 * expired one the provider opened until its expiry grace has passed, because
 * it can still be paid (0009 D8).
 */
class CashInEligibility
{
    /**
     * @return array{allowed: bool, blocked_reason: string|null, min: int, max: int, left_today: int}
     */
    public function summary(User $user): array
    {
        $reason = $this->blockedReason($user);

        return [
            'allowed' => $reason === null,
            'blocked_reason' => $reason,
            'min' => (int) Settings::get('fees.cash_in_min'),
            'max' => (int) Settings::get('limits.cash_in_max'),
            'left_today' => $this->leftToday($user),
        ];
    }

    public function blockedReason(User $user): ?string
    {
        return match (true) {
            ! config('bayanihan.payments_live') => 'payments_not_live',
            $user->status !== UserStatus::Active => 'suspended',
            $user->tier === Tier::PhoneVerified => 'tier_too_low',
            $this->leftToday($user) < (int) Settings::get('fees.cash_in_min') => 'limit_reached',
            $this->pendingCount($user) >= (int) Settings::get('limits.max_pending_cash_ins') => 'limit_reached',
            default => null,
        };
    }

    public function leftToday(User $user): int
    {
        $today = (int) CashIn::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc())
            ->where(fn (Builder $query) => $this->payable($query->orWhere('status', CashInStatus::Paid)))
            ->sum('points');

        return max(0, (int) Settings::get('limits.cash_in_daily_max') - $today);
    }

    public function pendingCount(User $user): int
    {
        return CashIn::query()->where('user_id', $user->id)->where(fn (Builder $query) => $this->payable($query))->count();
    }

    /**
     * @param  Builder<CashIn>  $query
     * @return Builder<CashIn>
     */
    private function payable(Builder $query): Builder
    {
        return $query->orWhere('status', CashInStatus::Pending)->orWhere(fn (Builder $closed) => $closed
            ->whereIn('status', [CashInStatus::Failed, CashInStatus::Expired])
            ->whereNotNull('provider_ref')
            ->where('expires_at', '>', now()->subMinutes(ExpireCashIns::GRACE_MINUTES)));
    }
}
