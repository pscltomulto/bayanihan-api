<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The console session ends after session.admin_idle_minutes without a request
 * (decision 0008, Q3). A session without a stamp counts as fresh.
 */
class EndIdleAdminSession
{
    private const KEY = 'admin.last_seen_at';

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if (! Auth::guard('admin')->check()) {
            return $next($request);
        }

        $lastSeen = $session->get(self::KEY);

        if (is_int($lastSeen) && now()->getTimestamp() - $lastSeen > (int) config('session.admin_idle_minutes') * 60) {
            Auth::guard('admin')->logout();
            $session->invalidate();
            $session->regenerateToken();
            Inertia::clearHistory();

            return redirect()->route('admin.login');
        }

        $session->put(self::KEY, now()->getTimestamp());

        return $next($request);
    }
}
