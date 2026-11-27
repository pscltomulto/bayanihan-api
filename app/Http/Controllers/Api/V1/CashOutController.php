<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreCashOutRequest;
use App\Http\Resources\V1\CashOutResource;
use App\Models\CashOut;
use App\Models\User;
use App\Services\CashOutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * @group Wallet
 *
 * Cashing points out to a GCash or Maya account. The points leave available
 * at once and wait in pending_cash_out until the payout is sent; a failed
 * payout returns them.
 */
class CashOutController extends Controller
{
    /**
     * Request a cash-out
     *
     * ID-verified users only. Sends points − fee to one of your payout
     * accounts; the fee is fees.cash_out_fee at the time of the request.
     * Once per day (Philippine time) by default; a refunded cash-out does not
     * count. A payout account can be used once its usable_from has passed.
     * The same Idempotency-Key with the same body returns the stored cash-out
     * with 200 and moves no points again; with another body it is 409.
     *
     * @authenticated
     *
     * @header Idempotency-Key 7c1e9a2b-4d3f-4a8e-b6c1-2e5f9d8a7b30
     *
     * @bodyParam points integer required Points to cash out, between fees.cash_out_min and limits.cash_out_max. Example: 1000
     * @bodyParam payout_account string required The ulid of one of your payout accounts. Example: 01jcc4k8p0r2t4v6x8z0b2d4f6
     *
     * @response 201 {"data": {"ulid": "01jcd1m3p5r7t9v1x3z5b7d9f1", "points": 1000, "fee": 15, "net_amount": 985, "channel": "gcash", "account_number_masked": "•••• 4567", "status": "requested", "failure_reason": null, "paid_at": null, "created_at": "2026-11-12T03:10:00Z"}}
     * @response 200 scenario="Replayed Idempotency-Key" {"data": {"ulid": "01jcd1m3p5r7t9v1x3z5b7d9f1", "points": 1000, "fee": 15, "net_amount": 985, "channel": "gcash", "account_number_masked": "•••• 4567", "status": "requested", "failure_reason": null, "paid_at": null, "created_at": "2026-11-12T03:10:00Z"}}
     * @response 403 scenario="Not ID-verified" {"message": "Verify your ID before cashing out.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 403 scenario="Suspended" {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 403 scenario="Re-verification needed" {"message": "Please verify your ID again before cashing out.", "code": "REVERIFY_REQUIRED", "errors": {}}
     * @response 409 scenario="Not enough points" {"message": "Not enough points for this operation.", "code": "INSUFFICIENT_POINTS", "errors": {}}
     * @response 409 scenario="Cash-outs paused" {"message": "Cash-out is frozen for this wallet.", "code": "CASH_OUT_FROZEN", "errors": {}}
     * @response 409 scenario="Daily count" {"message": "You can cash out once a day.", "code": "LIMIT_REACHED", "errors": {"limit": "cash_outs_per_day", "max": 1}}
     * @response 409 scenario="New payout account" {"message": "This payout account can be used for cash-outs a little later.", "code": "PAYOUT_ACCOUNT_COOLING_DOWN", "errors": {"available_at": "2026-11-13T03:00:00Z"}}
     * @response 409 scenario="Key reused with another body" {"message": "This idempotency key was already used for a different operation.", "code": "IDEMPOTENCY_CONFLICT", "errors": {}}
     * @response 422 {"message": "Choose one of your payout accounts.", "code": "VALIDATION_FAILED", "errors": {"payout_account": ["Choose one of your payout accounts."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     * @response 503 {"message": "Cash-ins and cash-outs are not available yet.", "code": "PAYMENTS_NOT_LIVE", "errors": {}}
     */
    public function store(StoreCashOutRequest $request, CashOutService $cashOuts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$cashOut, $created] = $cashOuts->request($user, $request->points(), $request->payoutAccount(), $request->idempotencyKey());

        return (new CashOutResource($cashOut))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Show a cash-out
     *
     * Your own cash-outs only. status is requested, processing, paid, failed
     * or refunded; failure_reason is a code. Works while suspended and while
     * payments are not live.
     *
     * @authenticated
     *
     * @urlParam cashOut_ulid string required The cash-out ulid. Example: 01jcd1m3p5r7t9v1x3z5b7d9f1
     *
     * @response 200 {"data": {"ulid": "01jcd1m3p5r7t9v1x3z5b7d9f1", "points": 1000, "fee": 15, "net_amount": 985, "channel": "gcash", "account_number_masked": "•••• 4567", "status": "paid", "failure_reason": null, "paid_at": "2026-11-12T03:20:00Z", "created_at": "2026-11-12T03:10:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(CashOut $cashOut): CashOutResource
    {
        Gate::authorize('view', $cashOut);

        return new CashOutResource($cashOut);
    }
}
