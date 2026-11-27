<?php

namespace App\Services;

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserStats;
use App\Notifications\NewSignIn;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phone sign-in: checks the code, finds or creates the user and issues the
 * app token (decision 0003) or, for the web app, starts its session (decision 0011).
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
     * transaction. Closed, deleted and platform accounts are refused. With a
     * session (the web app) the user is signed in on it and no token is made.
     *
     * @return array{token: string|null, is_new: bool, user: User}
     */
    public function signIn(string $phone, string $code, string $ip, ?string $deviceName, ?Session $session = null): array
    {
        $this->otp->verify($phone, $code, $ip);

        $result = DB::transaction(function () use ($phone, $deviceName, $session): array {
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

            $token = null;

            if ($session === null) {
                $token = $user->createToken($tokenName);
                $this->pruneTokens($user);
            }

            if (! $isNew) {
                // Queued once the sign-in has committed; a queue outage then must not turn it into a 500.
                DB::afterCommit(fn () => rescue(fn () => $user->notify(new NewSignIn($tokenName))));
            }

            // Sanctum returns "{id}|bayn_..."; it finds the token by the hash of the part after "|".
            return ['token' => $token === null ? null : Str::after($token->plainTextToken, '|'), 'is_new' => $isNew, 'user' => $user];
        }, attempts: 3);

        if ($session !== null) {
            $this->startSession($result['user'], $session);
        }

        return $result;
    }

    /**
     * login() gives the session a new id (no fixation); the CSRF token is
     * rotated too, and the session remembers the user's session_version so
     * signing out everywhere can end it.
     */
    private function startSession(User $user, Session $session): void
    {
        Auth::guard('web')->login($user);
        $session->regenerateToken();
        $session->put(User::SESSION_VERSION_KEY, $user->session_version);
    }

    /**
     * Delete the token this request was made with; its device goes with it
     * (devices.personal_access_token_id cascades). A web app session is ended
     * instead.
     */
    public function signOut(User $user, ?Session $session): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return;
        }

        $this->endSession($session);
    }

    /**
     * Sign out every device, including the one making the request, and forget
     * every push device so no notice reaches a phone that is no longer theirs.
     * Bumping session_version ends every web app session on its next request.
     */
    public function revokeAll(User $user, ?Session $session): void
    {
        DB::transaction(function () use ($user): void {
            $user->devices()->delete();
            $user->tokens()->delete();
            $user->increment('session_version');
        });

        if (! $user->currentAccessToken() instanceof PersonalAccessToken) {
            $this->endSession($session);
        }
    }

    public function endSession(?Session $session): void
    {
        Auth::guard('web')->logout();
        $session?->invalidate();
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
