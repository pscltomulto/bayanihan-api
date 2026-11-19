<?php

namespace App\Http\Middleware;

use App\Enums\AdminAbility;
use App\Models\AdminUser;
use App\Services\Admin\AdminGate;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Horizon's writes (retrying or forgetting a failed job, which can re-run a
 * money job, and changing monitored tags) are for the owner only, with a
 * password confirmed in the last 15 minutes (decision 0010, Q3).
 */
class GuardOpsWrites
{
    public function __construct(
        private readonly AdminGate $gate,
        private readonly RequirePassword $requirePassword,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $request->is(trim((string) config('horizon.path'), '/').'/api/*')) {
            return $next($request);
        }

        $staff = Auth::guard('admin')->user();

        if (! $staff instanceof AdminUser || ! $this->gate->allows($staff, AdminAbility::OpsManage)) {
            abort(403);
        }

        return $this->requirePassword->handle($request, $next, 'password.confirm', 900);
    }
}
