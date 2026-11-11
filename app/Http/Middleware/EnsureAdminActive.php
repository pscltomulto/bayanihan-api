<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A staff member deactivated mid-session, or whose session_version moved on
 * (a password change elsewhere, or an owner's password or 2FA reset), is
 * signed out on their next request.
 */
class EnsureAdminActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $staff = Auth::guard('admin')->user();

        if ($staff instanceof AdminUser && (! $staff->active || (int) $request->session()->get(AdminUser::SESSION_VERSION_KEY, 0) !== $staff->session_version)) {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            return redirect()->route('admin.login');
        }

        return $next($request);
    }
}
