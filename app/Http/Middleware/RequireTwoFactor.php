<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff without a confirmed TOTP secret reach only the setup page, Fortify's
 * two-factor endpoints and sign-out (decision 0008, Q3).
 */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $staff = Auth::guard('admin')->user();

        if ($staff instanceof AdminUser && ! $staff->hasConfirmedTwoFactor()) {
            return redirect()->route('admin.two-factor.setup');
        }

        return $next($request);
    }
}
