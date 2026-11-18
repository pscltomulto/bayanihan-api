<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Models\AdminUser;
use App\Models\CashOut;
use App\Services\Admin\AdminGate;
use App\Services\Admin\PayoutAdminService;
use App\Services\CashOutService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cash-outs, newest first; ?status=failed is the failed-payouts queue,
 * oldest first (same-day target): failed, held (but not the fraud and
 * dormant review holds) and stuck processing payouts. Each row carries what staff may do with it now. The payout
 * account number and name never leave the server.
 */
class CashOutController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, AdminGate $gate, PayoutAdminService $payouts): Response
    {
        $staff = $this->staff($request);
        $failed = $request->string('status')->toString() === CashOutStatus::Failed->value;
        $canManage = $gate->allows($staff, AdminAbility::PayoutsManage);

        $page = CashOut::query()
            ->with(['user' => fn ($query) => $query->withTrashed()->select(['id', 'ulid', 'display_name'])])
            ->when($failed, fn (Builder $query) => $query
                ->where(fn (Builder $queue) => $queue
                    ->where('status', CashOutStatus::Failed)
                    ->orWhere(fn (Builder $held) => $held->where('status', CashOutStatus::Held)
                        ->where(fn (Builder $reason) => $reason->whereNull('held_reason')->orWhereNotIn('held_reason', CashOutService::REVIEW_HOLDS)))
                    ->orWhereIn('id', CashOut::stuckPayouts()->reorder()->select('id')))
                ->orderBy('created_at')->orderBy('id'))
            ->when(! $failed, fn (Builder $query) => $query->orderByDesc('id'))
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        $releasable = $canManage ? $payouts->releasable(new Collection($page->items())) : [];

        return Inertia::render('Admin/CashOuts/Index', [
            'cash_outs' => [
                'data' => array_map(function (CashOut $cashOut) use ($staff, $canManage, $payouts, $gate, $releasable): array {
                    $acts = $canManage && $cashOut->user !== null && ! $gate->isSelf($staff, $cashOut->user);

                    return [
                        'ulid' => $cashOut->ulid,
                        'user' => $cashOut->user === null ? null : ['ulid' => $cashOut->user->ulid, 'display_name' => $cashOut->user->display_name],
                        'points' => $cashOut->points,
                        'fee' => $cashOut->fee,
                        'net_amount' => $cashOut->net_amount,
                        'channel' => $cashOut->channel->value,
                        'status' => $cashOut->status->value,
                        'held_reason' => $cashOut->held_reason,
                        'outcome_unknown' => $cashOut->outcome_unknown,
                        'failure_reason' => $cashOut->failure_reason,
                        'retry_count' => $cashOut->retry_count,
                        'attempted_at' => $cashOut->attempted_at?->toIso8601ZuluString(),
                        'paid_at' => $cashOut->paid_at?->toIso8601ZuluString(),
                        'failed_at' => $cashOut->status === CashOutStatus::Failed ? $cashOut->failed_at?->toIso8601ZuluString() : null,
                        'created_at' => $cashOut->created_at?->toIso8601ZuluString(),
                        'updated_at' => $cashOut->updated_at?->toIso8601ZuluString(),
                        'can_retry' => $acts && $payouts->canRetry($cashOut),
                        'retry_available_at' => $payouts->retryNotBefore($cashOut)?->toIso8601ZuluString(),
                        'can_refund' => $acts && $payouts->canRefund($cashOut),
                        'refund_available_at' => $payouts->refundNotBefore($cashOut)?->toIso8601ZuluString(),
                        'can_release' => $acts && ($releasable[$cashOut->id] ?? false),
                        'can_reprocess' => $acts && $payouts->canReprocess($cashOut),
                    ];
                }, $page->items()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filter' => $failed ? CashOutStatus::Failed->value : null,
            'payments_live' => (bool) config('bayanihan.payments_live'),
            'payments_fake' => config('bayanihan.payments.driver') === PaymentProvider::Fake->value,
            'can_manage' => $canManage,
        ]);
    }

    public function retry(ModerationReasonRequest $request, string $cashOut, PayoutAdminService $payouts): RedirectResponse
    {
        $payouts->retry($this->staff($request), $this->cashOut($cashOut), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Payout queued.');
    }

    public function refund(ModerationReasonRequest $request, string $cashOut, PayoutAdminService $payouts): RedirectResponse
    {
        $payouts->refund($this->staff($request), $this->cashOut($cashOut), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Refunded. The points are back in the user\'s wallet.');
    }

    public function release(ModerationReasonRequest $request, string $cashOut, PayoutAdminService $payouts): RedirectResponse
    {
        $payouts->release($this->staff($request), $this->cashOut($cashOut), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Released. The payout is on its way.');
    }

    public function reprocessEvents(ModerationReasonRequest $request, string $cashOut, PayoutAdminService $payouts): RedirectResponse
    {
        $events = $payouts->reprocessEvents($this->staff($request), $this->cashOut($cashOut), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', $events === 0 ? 'No events to reprocess.' : 'The provider\'s events for this payout are being processed again.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }

    private function cashOut(string $ulid): CashOut
    {
        return CashOut::query()->where('ulid', strtolower($ulid))->firstOrFail();
    }
}
