<?php

namespace App\Http\Middleware;

use App\Enums\Tier;
use App\Models\User;
use App\Services\WalletService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stamps users.last_active_at on authenticated requests, at most once every 5
 * minutes, without touching updated_at. A return after 90 days or more idle
 * by a tier 2 user or one holding points stamps reverify_required_at once
 * (decision 0003 #4).
 */
class TouchLastActive
{
    private const INTERVAL_MINUTES = 5;

    private const REVERIFY_IDLE_DAYS = 90;

    public function __construct(private readonly WalletService $wallets) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ($user->last_active_at === null || $user->last_active_at->lte(now()->subMinutes(self::INTERVAL_MINUTES)))) {
            $now = now();

            if ($user->reverify_required_at === null
                && $user->last_active_at?->lte($now->copy()->subDays(self::REVERIFY_IDLE_DAYS))
                && ($user->tier === Tier::IdVerified || $this->wallets->holdsPoints($user))) {
                $stamped = User::query()->whereKey($user->id)->whereNull('reverify_required_at')->toBase()->update(['reverify_required_at' => $now]);

                if ($stamped > 0) {
                    $user->reverify_required_at = $now;
                    $user->syncOriginalAttribute('reverify_required_at');
                }
            }

            User::query()->whereKey($user->id)->toBase()->update(['last_active_at' => $now]);
            $user->last_active_at = $now;
            $user->syncOriginalAttribute('last_active_at');
        }

        return $next($request);
    }
}
