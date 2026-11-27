<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePayoutAccountRequest;
use App\Http\Requests\Api\V1\UpdatePayoutAccountRequest;
use App\Http\Resources\V1\PayoutAccountResource;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\PayoutAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * @group Wallet
 *
 * Where cash-outs are sent: GCash or Maya mobile numbers in the user's
 * ID-verified legal name. Numbers are only ever shown masked.
 */
class PayoutAccountController extends Controller
{
    /**
     * List my payout accounts
     *
     * Suspended users can read them. usable_from is when a cash-out to the
     * account is first allowed.
     *
     * @authenticated
     *
     * @response 200 {"data": [{"ulid": "01jcc4k8p0r2t4v6x8z0b2d4f6", "channel": "gcash", "account_number_masked": "•••• 4567", "is_default": true, "usable_from": "2026-11-13T03:00:00Z", "created_at": "2026-11-12T03:00:00Z"}]}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return PayoutAccountResource::collection(PayoutAccount::query()->where('user_id', $user->id)->orderBy('id')->get());
    }

    /**
     * Add a payout account
     *
     * ID-verified users only, at most 3 accounts. The name on the account is
     * always your verified legal name; a name sent here is ignored. The first
     * account becomes the default. A cash-out to a new account is allowed
     * from usable_from (24 hours after adding), and you get a notice that it
     * was added.
     *
     * @authenticated
     *
     * @bodyParam channel string required gcash or maya. Example: gcash
     * @bodyParam account_number string required 11 digits starting with 09. Example: 09XXXXXXXXX
     *
     * @response 201 {"data": {"ulid": "01jcc4k8p0r2t4v6x8z0b2d4f6", "channel": "gcash", "account_number_masked": "•••• 4567", "is_default": true, "usable_from": "2026-11-13T03:00:00Z", "created_at": "2026-11-12T03:00:00Z"}}
     * @response 403 scenario="Not ID verified" {"message": "Verify your ID before adding a payout account.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 403 scenario="Suspended" {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 403 scenario="Re-verification pending" {"message": "Please verify your ID again before adding a payout account.", "code": "REVERIFY_REQUIRED", "errors": {}}
     * @response 409 {"message": "You can have at most 3 payout accounts.", "code": "LIMIT_REACHED", "errors": {"limit": "max_payout_accounts", "max": 3}}
     * @response 422 {"message": "You already added this account.", "code": "VALIDATION_FAILED", "errors": {"account_number": ["You already added this account."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StorePayoutAccountRequest $request, PayoutAccountService $accounts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new PayoutAccountResource($accounts->add($user, $request->channel(), $request->accountNumber())))
            ->response()->setStatusCode(201);
    }

    /**
     * Make a payout account the default
     *
     * Only is_default: true is accepted; to change a number, delete the
     * account and add the new one.
     *
     * @authenticated
     *
     * @urlParam payoutAccount_ulid string required The account ulid. Example: 01jcc4k8p0r2t4v6x8z0b2d4f6
     *
     * @bodyParam is_default boolean required Must be true. Example: true
     *
     * @response 200 {"data": {"ulid": "01jcc4k8p0r2t4v6x8z0b2d4f6", "channel": "maya", "account_number_masked": "•••• 4567", "is_default": true, "usable_from": "2026-11-13T03:00:00Z", "created_at": "2026-11-12T03:00:00Z"}}
     * @response 403 {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function update(UpdatePayoutAccountRequest $request, PayoutAccount $payoutAccount, PayoutAccountService $accounts): PayoutAccountResource
    {
        Gate::authorize('update', $payoutAccount);
        /** @var User $user */
        $user = $request->user();

        return new PayoutAccountResource($accounts->makeDefault($user, $payoutAccount));
    }

    /**
     * Delete a payout account
     *
     * Cash-outs already requested still go to the account they were sent to.
     * Deleting the default makes the newest remaining account the default.
     *
     * @authenticated
     *
     * @urlParam payoutAccount_ulid string required The account ulid. Example: 01jcc4k8p0r2t4v6x8z0b2d4f6
     *
     * @response 204 scenario="Deleted"
     * @response 403 {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function destroy(Request $request, PayoutAccount $payoutAccount, PayoutAccountService $accounts): Response
    {
        Gate::authorize('delete', $payoutAccount);
        /** @var User $user */
        $user = $request->user();
        $accounts->remove($user, $payoutAccount);

        return response()->noContent();
    }
}
