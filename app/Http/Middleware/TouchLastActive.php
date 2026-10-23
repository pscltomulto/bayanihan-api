<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stamps users.last_active_at on authenticated requests, at most once every 5
 * minutes, without touching updated_at.
 */
class TouchLastActive
{
    private const INTERVAL_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ($user->last_active_at === null || $user->last_active_at->lte(now()->subMinutes(self::INTERVAL_MINUTES)))) {
            $now = now();
            User::query()->whereKey($user->id)->toBase()->update(['last_active_at' => $now]);
            $user->last_active_at = $now;
            $user->syncOriginalAttribute('last_active_at');
        }

        return $next($request);
    }
}
