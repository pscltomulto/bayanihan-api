<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Services\SettlementService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettlementController extends Controller
{
    public function index(Request $request, SettlementService $settlements): Response
    {
        $request->validate(['day' => ['nullable', 'date_format:Y-m-d']]);

        $day = SettlementService::day($request->filled('day') ? $request->string('day')->toString() : null);
        $provider = PaymentProvider::tryFrom((string) config('bayanihan.payments.driver'));
        $live = (bool) config('bayanihan.payments_live');
        $comparison = $live && $provider !== null ? $settlements->compare($provider, $day) : null;

        return Inertia::render('Admin/Settlements/Index', [
            'day' => $day->format('Y-m-d'),
            'yesterday' => SettlementService::day()->format('Y-m-d'),
            'provider' => $provider?->value,
            'payments_live' => $live,
            'payments_fake' => $provider === PaymentProvider::Fake,
            'totals' => $comparison['totals'] ?? ['cash_in' => ['ours' => 0, 'theirs' => 0], 'payout' => ['ours' => 0, 'theirs' => 0]],
            'mismatches' => $comparison['mismatches'] ?? [],
            'webhook_problems' => $comparison['webhook_problems'] ?? [],
        ]);
    }
}
