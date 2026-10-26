<?php

namespace App\Services;

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Models\Device;
use App\Models\User;
use App\Models\UserStats;
use App\Notifications\NewSignIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phone sign-in: checks the code, finds or creates the user and issues the
 * app token (decision 0003).
 */
class AuthService
{
    public const DEFAULT_TOKEN_NAME = 'app';

    public const MAX_TOKENS = 10;

    public function __construct(
        private readonly OtpService $otp,
        private readonly WalletService $wallets,
    ) {}

    /**
     * A new phone gets the user (tier 0), its stats row and its wallet in one
     * transaction. Closed, deleted and platform accounts are refused.
     *
     * @return array{token: string, is_new: bool, user: User}
     */
    public function signIn(string $phone, string $code, string $ip, ?string $deviceName): array
    {
        $this->otp->verify($phone, $code, $ip);

        return DB::transaction(function () use ($phone, $deviceName): array {
            $tokenName = $deviceName ?? self::DEFAULT_TOKEN_NAME;

            if (! OtpService::maySignIn($phone)) {
                throw new AccountClosed;
            }

            $user = User::query()->where('phone', $phone)->lockForUpdate()->first();
            $isNew = $user === null;

            if ($user === null) {
                $user = $this->createUser($phone);
            } elseif ($user->status === UserStatus::Closed) {
                // Re-checked under the row lock: the account may have closed since maySignIn().
                throw new AccountClosed;
            }

            $token = $user->createToken($tokenName);
            $this->pruneTokens($user);

            if (! $isNew) {
                $user->notify(new NewSignIn($tokenName));
            }

            // Sanctum returns "{id}|bayn_..."; it finds the token by the hash of the part after "|".
            return ['token' => Str::after($token->plainTextToken, '|'), 'is_new' => $isNew, 'user' => $user];
        }, attempts: 3);
    }

    /**
     * Delete the token this request was made with and the device registered with it.
     */
    public function signOut(User $user): void
    {
        // The API authenticates by bearer token only (no stateful SPA sessions).
        $token = $user->currentAccessToken();

        DB::transaction(function () use ($token): void {
            Device::query()->where('personal_access_token_id', $token->getKey())->delete();
            $token->delete();
        });
    }

    /**
     * Sign out every device, including the one making the request, and forget
     * every push device so no notice reaches a phone that is no longer theirs.
     */
    public function revokeAll(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->devices()->delete();
            $user->tokens()->delete();
        });
    }

    /**
     * Keep the MAX_TOKENS most recently used tokens.
     */
    private function pruneTokens(User $user): void
    {
        $keep = $user->tokens()
            ->orderByRaw('COALESCE(last_used_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit(self::MAX_TOKENS)
            ->pluck('id');

        $user->tokens()->whereNotIn('id', $keep)->delete();
    }

    private function createUser(string $phone): User
    {
        $user = new User;
        $user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'language' => Language::Fil,
            'tier' => Tier::PhoneVerified,
            'status' => UserStatus::Active,
        ])->save();

        $stats = new UserStats;
        $stats->user_id = $user->id;
        $stats->save();

        $this->wallets->openWallet($user);

        return $user->refresh();
    }
}
