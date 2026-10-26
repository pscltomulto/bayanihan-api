<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A closed account's tokens should already be gone; one that survived is
 * refused and deleted on first use.
 */
class RejectClosedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->status === UserStatus::Closed) {
            $user->currentAccessToken()->delete();

            throw new AccountClosed;
        }

        return $next($request);
    }
}
