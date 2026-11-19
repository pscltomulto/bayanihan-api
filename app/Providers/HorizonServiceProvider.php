<?php

namespace App\Providers;

use App\Enums\AdminAbility;
use App\Models\AdminUser;
use App\Services\Admin\AdminGate;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /**
     * The same check in every environment: the package's default lets anyone
     * in on local.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn ($request) => Gate::check('viewHorizon', [$request->user()]));
    }

    /**
     * auth:admin makes the console guard the request's default, so the gate
     * receives the staff member (decision 0010, Q3).
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($staff = null) => $staff instanceof AdminUser && $this->app->make(AdminGate::class)->allows($staff, AdminAbility::OpsView));
    }
}
