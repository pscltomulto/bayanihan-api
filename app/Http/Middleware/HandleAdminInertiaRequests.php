<?php

namespace App\Http\Middleware;

use Inertia\Middleware;

class HandleAdminInertiaRequests extends Middleware
{
    protected $rootView = 'admin';
}
