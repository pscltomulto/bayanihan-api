<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountSuspended;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suspended users are read-only (decision 0003 #2). Closed accounts never get
 * here: RejectClosedAccount runs on every authenticated route.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->status === UserStatus::Suspended) {
            throw new AccountSuspended;
        }

        return $next($request);
    }
}
