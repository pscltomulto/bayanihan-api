<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CashOutStatus;
use App\Http\Controllers\Controller;
use App\Models\CashOut;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only cash-outs, newest first; ?status=failed is the failed-payouts
 * queue, oldest first (same-day target). Retrying a payout ships with
 * Phase 9 (Q18), so can_retry stays false and there is no write route.
 * The payout account number and name never leave the server.
 */
class CashOutController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $failed = $request->string('status')->toString() === CashOutStatus::Failed->value;

        $page = CashOut::query()
            ->with(['user' => fn ($query) => $query->withTrashed()->select(['id', 'ulid', 'display_name'])])
            ->when($failed, fn (Builder $query) => $query->where('status', CashOutStatus::Failed)->orderBy('created_at')->orderBy('id'))
            ->when(! $failed, fn (Builder $query) => $query->orderByDesc('id'))
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/CashOuts/Index', [
            'cash_outs' => [
                'data' => array_map(fn (CashOut $cashOut) => [
                    'ulid' => $cashOut->ulid,
                    'user' => $cashOut->user === null ? null : ['ulid' => $cashOut->user->ulid, 'display_name' => $cashOut->user->display_name],
                    'points' => $cashOut->points,
                    'fee' => $cashOut->fee,
                    'net_amount' => $cashOut->net_amount,
                    'channel' => $cashOut->channel->value,
                    'status' => $cashOut->status->value,
                    'failure_reason' => $cashOut->failure_reason,
                    'retry_count' => $cashOut->retry_count,
                    'paid_at' => $cashOut->paid_at?->toIso8601ZuluString(),
                    'created_at' => $cashOut->created_at?->toIso8601ZuluString(),
                    'updated_at' => $cashOut->updated_at?->toIso8601ZuluString(),
                ], $page->items()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filter' => $failed ? CashOutStatus::Failed->value : null,
            'payments_live' => (bool) config('bayanihan.payments_live'),
            'can_retry' => false,
        ]);
    }
}
