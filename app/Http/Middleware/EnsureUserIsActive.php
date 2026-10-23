<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\AccountSuspended;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suspended users are read-only (decision 0003 #2): routes that change data
 * answer 403 ACCOUNT_SUSPENDED (ACCOUNT_CLOSED for a closed account).
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->status !== UserStatus::Active) {
            throw $user->status === UserStatus::Closed ? new AccountClosed : new AccountSuspended;
        }

        return $next($request);
    }
}
