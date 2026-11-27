<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\AuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A closed account's tokens should already be gone; one that survived is
 * refused and deleted on first use, and a web app session is ended.
 */
class RejectClosedAccount
{
    public function __construct(private readonly AuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->status === UserStatus::Closed) {
            $token = $user->currentAccessToken();

            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            } else {
                $this->auth->endSession($request->hasSession() ? $request->session() : null);
            }

            throw new AccountClosed;
        }

        return $next($request);
    }
}
