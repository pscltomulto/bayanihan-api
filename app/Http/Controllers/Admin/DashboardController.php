<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Queries\Admin\DashboardStats;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(DashboardStats $stats): Response
    {
        $data = $stats->get();

        if (Gate::denies('admin.money.view')) {
            $data['stats'] = Arr::except($data['stats'], ['escrow_points', 'cash_ins_today', 'cash_outs_today']);
            $data['queues'] = Arr::except($data['queues'], ['failed_payouts']);
        }

        if (Gate::denies('admin.fraud.manage')) {
            $data['queues'] = Arr::except($data['queues'], ['fraud_flags']);
        }

        return Inertia::render('Admin/Dashboard', [
            ...$data,
            'paymentsLive' => (bool) config('bayanihan.payments_live'),
            'paymentsFake' => config('bayanihan.payments.driver') === PaymentProvider::Fake->value,
        ]);
    }
}
