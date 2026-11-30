<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;

/**
 * CSRF for the PWA's cookie session. The token travels in the body of GET
 * /api/v1/auth/csrf, so no XSRF-TOKEN cookie is written (it would clash with
 * the console's on the same host). The app is always another origin, so a
 * Sec-Fetch-Site header never stands in for the token, and the check runs in
 * tests too, where the framework would skip it.
 *
 * It is also the one step of Sanctum's stateful stack that every app request
 * passes after StartSession has read the session and before it saves it, a
 * refused one included, so the session's lifetime is settled here: 30 days
 * when signed in, the guest lifetime otherwise.
 */
class ValidateApiCsrfToken extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next)
    {
        try {
            return parent::handle($request, $next);
        } finally {
            $this->settleSessionLifetime($request);
        }
    }

    protected function hasValidOrigin($request)
    {
        return false;
    }

    protected function runningUnitTests()
    {
        return false;
    }

    /**
     * UseAppSession built the handler for 30 days, so a signed-in session idle
     * for weeks can still be read. A guest session gets a handler built for
     * its own lifetime by a separate manager: StartSession saves the main
     * manager's store, which must stay this session.
     */
    private function settleSessionLifetime(Request $request): void
    {
        if (Auth::guard('web')->check()) {
            config(['session.lifetime' => config('session.app_lifetime')]);

            return;
        }

        config(['session.lifetime' => config('session.app_guest_lifetime')]);
        $request->session()->setHandler((new SessionManager(app()))->driver()->getHandler());
    }
}
