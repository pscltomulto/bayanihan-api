<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Payments\SettlementLine;
use App\Services\SettlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type SettlementLineArray from SettlementLine
 */
class SettlementController extends Controller
{
    private const CACHE_MINUTES = 10;

    public function index(Request $request, SettlementService $settlements): Response
    {
        $request->validate(['day' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.SettlementService::day()->format('Y-m-d')]]);

        $day = SettlementService::day($request->filled('day') ? $request->string('day')->toString() : null);
        $provider = PaymentProvider::tryFrom((string) config('bayanihan.payments.driver'));
        $live = (bool) config('bayanihan.payments_live');
        $comparison = null;

        if ($live && $provider !== null) {
            /** @var list<SettlementLineArray> $cached */
            $cached = Cache::remember(
                "admin:settlements:report:{$provider->value}:{$day->format('Y-m-d')}",
                now()->addMinutes(self::CACHE_MINUTES),
                fn () => array_map(fn (SettlementLine $line) => $line->toArray(), $settlements->report($provider, $day)),
            );
            $comparison = $settlements->compare($provider, $day, array_map(SettlementLine::fromArray(...), $cached));
        }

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
