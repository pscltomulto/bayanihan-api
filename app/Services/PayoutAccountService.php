<?php

namespace App\Services;

use App\Enums\NotificationKind;
use App\Enums\PayoutChannel;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\ReverifyRequired;
use App\Exceptions\Domain\TierTooLow;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Notifications\AccountNotice;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Where a user's cash-outs go. Lock order (0009): the user row, then the
 * user's payout accounts by ascending id; the generated unique default_key
 * keeps one live default per user even if a path forgets the lock.
 */
class PayoutAccountService
{
    /**
     * @throws AccountSuspended|TierTooLow|ReverifyRequired|LimitReached|ValidationException
     */
    public function add(User $user, PayoutChannel $channel, string $number): PayoutAccount
    {
        return DB::transaction(function () use ($user, $channel, $number): PayoutAccount {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($user->status !== UserStatus::Active) {
                throw new AccountSuspended;
            }

            if ($user->tier !== Tier::IdVerified) {
                throw new TierTooLow('Verify your ID before adding a payout account.');
            }

            if ($user->reverify_required_at !== null) {
                throw new ReverifyRequired('Please verify your ID again before adding a payout account.');
            }

            $accounts = $this->lockAccounts($user);

            if ($accounts->contains(fn (PayoutAccount $a) => $a->channel === $channel && $a->account_number === $number)) {
                throw ValidationException::withMessages(['account_number' => 'You already added this account.']);
            }

            $max = (int) Settings::get('limits.max_payout_accounts');

            if ($accounts->count() >= $max) {
                throw new LimitReached('max_payout_accounts', $max, "You can have at most {$max} payout accounts.");
            }

            $account = new PayoutAccount;
            $account->forceFill([
                'user_id' => $user->id,
                'channel' => $channel,
                'account_number' => $number,
                'account_name' => (string) $user->legal_name,
                'is_default' => $accounts->isEmpty(),
            ])->save();

            $label = $channel === PayoutChannel::Gcash ? 'GCash' : 'Maya';
            $user->notify(new AccountNotice(
                NotificationKind::PayoutAccountAdded,
                'Payout account added',
                "A {$label} account ending in ".substr($number, -4).' was added for cash-outs. If this was not you, contact Bayanihan support.',
            ));

            return $account->refresh();
        });
    }

    public function makeDefault(User $user, PayoutAccount $account): PayoutAccount
    {
        return DB::transaction(function () use ($user, $account): PayoutAccount {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $accounts = $this->lockAccounts($user);
            $target = $accounts->firstWhere('id', $account->id) ?? throw (new ModelNotFoundException)->setModel(PayoutAccount::class, [$account->ulid]);

            if (! $target->is_default) {
                $accounts->where('is_default', true)->each(fn (PayoutAccount $a) => $a->forceFill(['is_default' => false])->save());
                $target->forceFill(['is_default' => true])->save();
            }

            return $target;
        });
    }

    /**
     * Soft delete. Cash-outs keep their own snapshot of the number and name;
     * removing the default promotes the newest remaining account.
     */
    public function remove(User $user, PayoutAccount $account): void
    {
        DB::transaction(function () use ($user, $account): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $accounts = $this->lockAccounts($user);
            $target = $accounts->firstWhere('id', $account->id) ?? throw (new ModelNotFoundException)->setModel(PayoutAccount::class, [$account->ulid]);

            $target->delete();

            if ($target->is_default) {
                $accounts->reject(fn (PayoutAccount $a) => $a->id === $target->id)
                    ->sortByDesc(fn (PayoutAccount $a) => [$a->created_at?->getTimestamp(), $a->id])
                    ->first()
                    ?->forceFill(['is_default' => true])->save();
            }
        });
    }

    /**
     * @return Collection<int, PayoutAccount>
     */
    private function lockAccounts(User $user): Collection
    {
        return PayoutAccount::query()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();
    }
}
