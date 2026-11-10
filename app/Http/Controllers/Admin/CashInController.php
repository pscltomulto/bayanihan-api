<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashIn;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only cash-ins, newest first. Empty until payments go live in Phase 9 (Q18).
 */
class CashInController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $page = CashIn::query()
            ->with(['user' => fn ($query) => $query->withTrashed()->select(['id', 'ulid', 'display_name'])])
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/CashIns/Index', [
            'cash_ins' => [
                'data' => array_map(fn (CashIn $cashIn) => [
                    'ulid' => $cashIn->ulid,
                    'user' => $cashIn->user === null ? null : ['ulid' => $cashIn->user->ulid, 'display_name' => $cashIn->user->display_name],
                    'points' => $cashIn->points,
                    'amount_charged_centavos' => $cashIn->amount_charged_centavos,
                    'provider' => $cashIn->provider->value,
                    'channel' => $cashIn->channel->value,
                    'provider_ref' => $cashIn->provider_ref,
                    'status' => $cashIn->status->value,
                    'paid_at' => $cashIn->paid_at?->toIso8601ZuluString(),
                    'created_at' => $cashIn->created_at?->toIso8601ZuluString(),
                ], $page->items()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'payments_live' => (bool) config('bayanihan.payments_live'),
        ]);
    }
}
