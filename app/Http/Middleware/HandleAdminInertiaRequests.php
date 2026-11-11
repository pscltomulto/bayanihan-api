<?php

namespace App\Http\Middleware;

use App\Enums\AdminAbility;
use App\Models\AdminUser;
use App\Queries\Admin\DashboardStats;
use App\Services\Admin\AdminGate;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Middleware;

/**
 * Inertia props are readable in the page source, so the shared staff block
 * is only what the layout needs: never an email, a secret or an address.
 */
class HandleAdminInertiaRequests extends Middleware
{
    protected $rootView = 'admin';

    public function handle(Request $request, Closure $next)
    {
        Inertia::encryptHistory();

        return parent::handle($request, $next);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $staff = $request->user('admin');

        return [
            ...parent::share($request),
            'auth' => [
                'staff' => $staff instanceof AdminUser ? [
                    'name' => $staff->name,
                    'role' => $staff->role->value,
                    'abilities' => array_map(fn (AdminAbility $ability) => $ability->value, $staff->role->abilities()),
                ] : null,
            ],
            'timezone' => (string) config('app.display_timezone'),
            'queueCounts' => fn () => $staff instanceof AdminUser ? $this->queueCounts($staff) : null,
            'flash' => [
                'success' => $request->session()->get('flash.success'),
                'error' => $request->session()->get('flash.error'),
                ...$this->temporaryPassword($request),
            ],
        ];
    }

    /**
     * Only on the one page that shows it: other pages carry no such key.
     *
     * @return array{temporary_password?: string}
     */
    private function temporaryPassword(Request $request): array
    {
        $sealed = $request->session()->get('flash.temporary_password');

        if (! is_string($sealed)) {
            return [];
        }

        try {
            return ['temporary_password' => Crypt::decryptString($sealed)];
        } catch (DecryptException) {
            return [];
        }
    }

    /**
     * Menu badges, from the dashboard's one-minute cache.
     *
     * @return array<string, int>|null
     */
    private function queueCounts(AdminUser $staff): ?array
    {
        $gate = app(AdminGate::class);

        if (! $gate->allows($staff, AdminAbility::Dashboard)) {
            return null;
        }

        $queues = app(DashboardStats::class)->get()['queues'];
        $menu = ['verifications' => AdminAbility::VerificationsReview, 'disputes' => AdminAbility::DisputesView, 'reports' => AdminAbility::ReportsModerate, 'fraud_flags' => AdminAbility::FraudManage];

        $counts = [];

        foreach ($menu as $queue => $ability) {
            if ($gate->allows($staff, $ability)) {
                $counts[$queue] = $queues[$queue]['count'];
            }
        }

        return $counts;
    }
}
