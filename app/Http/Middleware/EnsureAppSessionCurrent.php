<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuthService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessions live in Redis and can't be listed by user, so "sign out
 * everywhere" bumps users.session_version and every web app session holding
 * an older version is ended on its next request. Runs in Sanctum's stateful
 * stack (sanctum.middleware.authenticate_session).
 */
class EnsureAppSessionCurrent
{
    public function __construct(private readonly AuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->hasSession() ? Auth::guard('web')->user() : null;

        if ($user instanceof User && (int) $request->session()->get(User::SESSION_VERSION_KEY, -1) !== $user->session_version) {
            $this->auth->endSession($request->session());

            throw new AuthenticationException;
        }

        return $next($request);
    }
}
