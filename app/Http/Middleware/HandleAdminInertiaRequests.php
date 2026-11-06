<?php

namespace App\Http\Middleware;

use App\Enums\AdminAbility;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Inertia props are readable in the page source, so the shared staff block
 * is only what the layout needs: never an email, a secret or an address.
 */
class HandleAdminInertiaRequests extends Middleware
{
    protected $rootView = 'admin';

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
            'flash' => [
                'success' => $request->session()->get('flash.success'),
                'error' => $request->session()->get('flash.error'),
            ],
        ];
    }
}
