<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Payments\PaymentGatewayManager;
use App\Services\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * @group Webhooks
 *
 * Called by the payment provider, not by the app.
 */
class PaymentWebhookController extends Controller
{
    /**
     * Receive a provider event
     *
     * Every request is stored before it is processed. A cash-in is paid only
     * from a verified checkout.paid event whose amount equals the amount
     * charged. A duplicate event, an event type that is not handled and a
     * processing error all answer 200; a failed event is retried later.
     * Bodies over 64 KB are refused and not stored. An invalid signature is
     * kept only as a short audit record, and more than 20 a minute from one
     * IP are refused with 429 and not stored.
     *
     * @unauthenticated
     *
     * @urlParam provider string required The provider. Only fake has a driver so far, outside production. Example: fake
     *
     * @header Fake-Signature t=1762916400,v1=5d0c9b1e2f…
     *
     * @bodyParam id string required The provider's event id. Example: evt_fake_01jce3t5v7x9z1b3d5f7h9k1m3
     * @bodyParam type string required checkout.paid, checkout.failed, checkout.expired, payout.paid or payout.failed; other types are stored and ignored. Example: checkout.paid
     * @bodyParam created integer required Unix time of the event. Example: 1762916400
     * @bodyParam data object required ref, amount_centavos and, for failures, failure_code.
     *
     * @response 200 {"received": true}
     * @response 400 {"message": "The webhook body could not be read.", "code": "INVALID_PAYLOAD", "errors": {}}
     * @response 401 {"message": "The webhook signature is not valid.", "code": "INVALID_SIGNATURE", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 413 {"message": "Content Too Large", "code": "PAYLOAD_TOO_LARGE", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function __invoke(Request $request, PaymentProvider $provider, PaymentGatewayManager $gateways, PaymentWebhookService $webhooks): JsonResponse
    {
        try {
            $gateway = $gateways->for($provider);
        } catch (LogicException) {
            abort(404);
        }

        $raw = $request->getContent();
        abort_if(strlen($raw) > PaymentWebhookService::MAX_BYTES, 413);

        $webhooks->receive($provider, $gateway, $raw, $request->headers->all(), $request->ip());

        return response()->json(['received' => true]);
    }
}
