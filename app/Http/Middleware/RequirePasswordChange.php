<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A staff member on an owner-set temporary password reaches only the
 * change-password page and sign-out, before even the 2FA setup (Q4, Q23).
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $staff = Auth::guard('admin')->user();

        if ($staff instanceof AdminUser && $staff->password_changed_at === null) {
            return redirect()->route('admin.password.change');
        }

        return $next($request);
    }
}
