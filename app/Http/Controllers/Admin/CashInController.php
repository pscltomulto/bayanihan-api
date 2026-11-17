<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CashInStatus;
use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Models\CashIn;
use App\Models\PaymentWebhook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only cash-ins, newest first, optionally one status. Each row lists
 * the provider's checkout events for its ref by their parsed fields only,
 * never the payload.
 */
class CashInController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $status = CashInStatus::tryFrom($request->string('status')->toString());

        $page = CashIn::query()
            ->with(['user' => fn ($query) => $query->withTrashed()->select(['id', 'ulid', 'display_name'])])
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        /** @var list<CashIn> $cashIns */
        $cashIns = $page->items();
        $webhooks = PaymentWebhook::query()
            ->whereIn('provider', array_values(array_unique(array_map(fn (CashIn $cashIn) => $cashIn->provider->value, $cashIns))))
            ->whereIn('event_ref', array_values(array_filter(array_map(fn (CashIn $cashIn) => $cashIn->provider_ref, $cashIns))))
            ->where('event_type', 'like', 'checkout.%')
            ->where('signature_valid', true)
            ->orderBy('id')
            ->get(['id', 'provider', 'event_ref', 'event_type', 'error', 'processed_at', 'created_at'])
            ->groupBy(fn (PaymentWebhook $webhook) => $webhook->provider->value.':'.$webhook->event_ref);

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
                    'failure_reason' => $cashIn->failure_reason,
                    'paid_at' => $cashIn->paid_at?->toIso8601ZuluString(),
                    'created_at' => $cashIn->created_at?->toIso8601ZuluString(),
                    'webhooks' => $webhooks->get($cashIn->provider->value.':'.$cashIn->provider_ref, collect())
                        ->map(fn (PaymentWebhook $webhook) => [
                            'event_type' => $webhook->event_type,
                            'error' => is_string($webhook->error) && preg_match('/\A[a-z_]{1,64}\z/', $webhook->error) === 1 ? $webhook->error : ($webhook->error === null ? null : 'processing_error'),
                            'processed_at' => $webhook->processed_at?->toIso8601ZuluString(),
                            'created_at' => $webhook->created_at->toIso8601ZuluString(),
                        ])
                        ->values()
                        ->all(),
                ], $cashIns),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filter' => $status?->value,
            'payments_live' => (bool) config('bayanihan.payments_live'),
            'payments_fake' => config('bayanihan.payments.driver') === PaymentProvider::Fake->value,
        ]);
    }
}
