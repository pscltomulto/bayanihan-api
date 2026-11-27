<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreCashInRequest;
use App\Http\Resources\V1\CashInResource;
use App\Models\CashIn;
use App\Models\User;
use App\Services\CashInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * @group Wallet
 *
 * Buying points through the payment provider's checkout. Points are added
 * only when the provider confirms the payment, never by the app's return
 * from the checkout page; poll the cash-in to see when it is paid.
 */
class CashInController extends Controller
{
    /**
     * Start a cash-in
     *
     * Profile-complete users and above. Opens a provider checkout for the
     * points and returns its URL. The same Idempotency-Key with the same body
     * returns the stored cash-in with 200 and opens no second checkout; with
     * another body it is 409. If the provider cannot open the checkout the
     * cash-in is kept as failed and the answer is 502 (any other checkout
     * error also keeps it failed): send a new key to try again. Unpaid
     * checkouts expire after expires_at.
     *
     * @authenticated
     *
     * @header Idempotency-Key 3f2a9c1e-7b4d-4e8a-9c21-5d6f8b7a1e04
     *
     * @bodyParam points integer required Points to buy (1 point = ₱1), between fees.cash_in_min and limits.cash_in_max. Example: 500
     * @bodyParam channel string required gcash or maya. Example: gcash
     *
     * @response 201 {"data": {"ulid": "01jcb2h6n8q0s2u4w6y8a0c2e4", "points": 500, "channel": "gcash", "provider": "fake", "amount_charged_centavos": 51250, "status": "pending", "failure_reason": null, "checkout_url": "https://staging.example/fake-gateway/checkout/fake_chk_01jcb2h6n8q0s2u4w6y8a0c2e4?amount=51250&channel=gcash&expires=1762920600&signature=4b1f…", "expires_at": "2026-11-12T04:10:00Z", "paid_at": null, "created_at": "2026-11-12T03:10:00Z"}}
     * @response 200 scenario="Replayed Idempotency-Key" {"data": {"ulid": "01jcb2h6n8q0s2u4w6y8a0c2e4", "points": 500, "channel": "gcash", "provider": "fake", "amount_charged_centavos": 51250, "status": "pending", "failure_reason": null, "checkout_url": "https://staging.example/fake-gateway/checkout/fake_chk_01jcb2h6n8q0s2u4w6y8a0c2e4?amount=51250&channel=gcash&expires=1762920600&signature=4b1f…", "expires_at": "2026-11-12T04:10:00Z", "paid_at": null, "created_at": "2026-11-12T03:10:00Z"}}
     * @response 403 scenario="Tier 0" {"message": "Complete your profile before buying points.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 403 scenario="Suspended" {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 409 scenario="Key reused with another body" {"message": "This idempotency key was already used for a different operation.", "code": "IDEMPOTENCY_CONFLICT", "errors": {}}
     * @response 409 scenario="Daily maximum" {"message": "You can buy at most 20000 points a day.", "code": "LIMIT_REACHED", "errors": {"limit": "cash_in_daily_max", "max": 20000}}
     * @response 409 scenario="Too many unpaid checkouts" {"message": "You can have at most 3 unpaid checkouts. A cancelled or declined checkout counts until shortly after it expires.", "code": "LIMIT_REACHED", "errors": {"limit": "max_pending_cash_ins", "max": 3}}
     * @response 422 {"message": "The points field must be at least 50.", "code": "VALIDATION_FAILED", "errors": {"points": ["The points field must be at least 50."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     * @response 502 {"message": "The payment provider could not be reached. Please try again.", "code": "PAYMENT_PROVIDER_UNAVAILABLE", "errors": {}}
     * @response 503 {"message": "Cash-ins and cash-outs are not available yet.", "code": "PAYMENTS_NOT_LIVE", "errors": {}}
     */
    public function store(StoreCashInRequest $request, CashInService $cashIns): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$cashIn, $created] = $cashIns->create($user, $request->points(), $request->channel(), $request->idempotencyKey());

        return (new CashInResource($cashIn))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Show a cash-in
     *
     * Your own cash-ins only. Poll after the checkout until status is paid,
     * failed or expired. Works while suspended and while payments are not live.
     *
     * @authenticated
     *
     * @urlParam cashIn_ulid string required The cash-in ulid. Example: 01jcb2h6n8q0s2u4w6y8a0c2e4
     *
     * @response 200 {"data": {"ulid": "01jcb2h6n8q0s2u4w6y8a0c2e4", "points": 500, "channel": "gcash", "provider": "fake", "amount_charged_centavos": 51250, "status": "paid", "failure_reason": null, "checkout_url": "https://staging.example/fake-gateway/checkout/fake_chk_01jcb2h6n8q0s2u4w6y8a0c2e4?amount=51250&channel=gcash&expires=1762920600&signature=4b1f…", "expires_at": "2026-11-12T04:10:00Z", "paid_at": "2026-11-12T03:12:00Z", "created_at": "2026-11-12T03:10:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(CashIn $cashIn): CashInResource
    {
        Gate::authorize('view', $cashIn);

        return new CashInResource($cashIn);
    }
}
