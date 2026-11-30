<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuthService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs in Sanctum's stateful stack (sanctum.middleware.authenticate_session),
 * inside StartSession, so it sees the user before the request and can change
 * the lifetime before the session is saved and its cookie written.
 *
 * Sessions live in Redis and can't be listed by user, so "sign out
 * everywhere" bumps users.session_version and a session holding an older
 * version is ended here. A session that is not signed in afterwards keeps
 * the short guest lifetime, so cookieless requests can't each leave a
 * 30-day session behind.
 */
class EnsureAppSessionCurrent
{
    public function __construct(private readonly AuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->hasSession() ? Auth::guard('web')->user() : null;

        if ($user instanceof User && (int) $request->session()->get(User::SESSION_VERSION_KEY, -1) !== $user->session_version) {
            $this->auth->endSession($request->session());
            $this->useGuestLifetime($request);

            throw new AuthenticationException;
        }

        $response = $next($request);

        if ($request->hasSession() && ! Auth::guard('web')->check()) {
            $this->useGuestLifetime($request);
        }

        return $response;
    }

    /**
     * The handler keeps the minutes it was built with, so the session gets a
     * handler built for the guest lifetime by a separate manager: StartSession
     * saves the main manager's store, which must stay this session. The
     * cookie's lifetime is read from config.
     */
    private function useGuestLifetime(Request $request): void
    {
        config(['session.lifetime' => config('session.app_guest_lifetime')]);
        $request->session()->setHandler((new SessionManager(app()))->driver()->getHandler());
    }
}
