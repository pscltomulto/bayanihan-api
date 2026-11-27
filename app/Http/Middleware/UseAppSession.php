<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;

/**
 * The PWA's session lives on its own cookie and lifetime, apart from the
 * console's (decision 0011). The session manager caches its store, and the
 * store and handler keep the cookie name and minutes they were built with, so
 * the drivers are rebuilt on the way in and again on the way out.
 */
class UseAppSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! EnsureFrontendRequestsAreStateful::fromFrontend($request)) {
            return $next($request);
        }

        $console = ['session.cookie' => config('session.cookie'), 'session.lifetime' => config('session.lifetime')];

        config(['session.cookie' => config('session.app_cookie'), 'session.lifetime' => config('session.app_lifetime')]);
        $this->rebuildSessionStore();

        try {
            return $next($request);
        } finally {
            config($console);
            $this->rebuildSessionStore();
        }
    }

    private function rebuildSessionStore(): void
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
    }
}
