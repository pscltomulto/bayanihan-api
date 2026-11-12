<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WalletHistoryRequest;
use App\Http\Resources\V1\WalletHistoryResource;
use App\Http\Resources\V1\WalletResource;
use App\Models\User;
use App\Models\Wallet;
use App\Queries\WalletHistoryQuery;
use App\Services\CashInEligibility;
use App\Services\CashOutEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Wallet
 *
 * The signed-in user's points. Suspended users can read them.
 */
class WalletController extends Controller
{
    /**
     * Show my wallet
     *
     * Balances in points (1 point = ₱1) and whether a cash-in or cash-out may
     * start now. blocked_reason is one of payments_not_live, tier_too_low,
     * suspended, under_review, reverify_required, limit_reached or
     * no_payout_account, and null when allowed. left_today is points for
     * cash-in and requests for cash-out, per Manila day.
     *
     * @authenticated
     *
     * @response 200 {"data": {"available": 1250, "locked": 300, "pending_cash_out": 0, "payments_live": true, "cash_in": {"allowed": true, "blocked_reason": null, "min": 50, "max": 10000, "left_today": 18750}, "cash_out": {"allowed": true, "blocked_reason": null, "min": 100, "max": 10000, "fee": 15, "left_today": 1}}}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     */
    public function show(Request $request, CashInEligibility $cashIn, CashOutEligibility $cashOut): WalletResource
    {
        /** @var User $user */
        $user = $request->user();
        $wallet = Wallet::query()->findOrFail($user->id);

        return new WalletResource($wallet, $cashIn->summary($user), $cashOut->summary($user, $wallet));
    }

    /**
     * List my wallet history
     *
     * One item per money event on my wallet, newest first, 20 per page. amount
     * is the change to my available points; buckets has the change to each
     * balance. kind is one of cash_in, task_posted, task_paid, task_settled,
     * task_refunded, fee, cash_out_requested, cash_out_paid, cash_out_refunded
     * or adjustment.
     *
     * @authenticated
     *
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"group_ulid": "01JCA7M2Q8R4T6V8X0Z2B4D6F8", "kind": "task_paid", "amount": 475, "buckets": {"available": 475, "locked": 0, "pending_cash_out": 0}, "task": {"ulid": "01JC9K3V8Y2K4M6N8P0Q2R4S6T", "title": "Linis ng bakuran sa Bantayan"}, "cash_in": null, "cash_out": null, "created_at": "2026-11-12T03:10:00Z"}], "meta": {"next_cursor": null, "per_page": 20}}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 422 {"message": "The cursor is not valid for this list.", "code": "VALIDATION_FAILED", "errors": {"cursor": ["The cursor is not valid for this list."]}}
     */
    public function history(WalletHistoryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$items, $next] = (new WalletHistoryQuery($user))->page($request->cursor());

        return new JsonResponse([
            'data' => array_map(fn (array $item) => (new WalletHistoryResource($item))->toArray($request), $items),
            'meta' => ['next_cursor' => $next, 'per_page' => WalletHistoryQuery::PER_PAGE],
        ]);
    }
}
