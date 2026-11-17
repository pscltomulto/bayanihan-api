<?php

namespace App\Payments;

use App\Exceptions\Domain\InvalidPayload;
use App\Exceptions\Domain\PaymentProviderUnavailable;
use App\Models\CashIn;
use App\Models\CashOut;
use Carbon\CarbonImmutable;

/**
 * The only way the app talks to a payment provider (golden rule 11: only
 * FakeGateway exists until a real provider is chosen). Resolve it through
 * PaymentGatewayManager, which refuses a provider in an environment it may not run in.
 */
interface PaymentGateway
{
    /**
     * Real drivers must give up on a provider call within this, so a payout
     * job always ends before its own timeout (ProcessCashOut::TIMEOUT_SECONDS).
     */
    public const HTTP_TIMEOUT_SECONDS = 30;

    /**
     * The checkout must close no later than $cashIn->expires_at, so it can't
     * be paid after the cash-in stops counting towards the caps.
     *
     * @throws PaymentProviderUnavailable
     */
    public function createCheckout(CashIn $cashIn): Checkout;

    /**
     * @param  array<string, list<string|null>|string|null>  $headers  lower-case names, as HeaderBag::all()
     */
    public function verifyWebhook(string $rawBody, array $headers): bool;

    /**
     * A paid event (checkout.paid, payout.paid) must carry its amount; a
     * payout.paid without one is retried, never applied.
     *
     * @throws InvalidPayload
     */
    public function parseWebhook(string $rawBody): WebhookEvent;

    /**
     * The same key twice must never pay twice.
     */
    public function sendPayout(CashOut $cashOut, string $idempotencyKey): PayoutResult;

    /**
     * What the provider settled in the Manila day starting at $day (decision
     * 0009 Q12): real drivers call the provider's report API or parse its file.
     *
     * @throws PaymentProviderUnavailable
     */
    public function settlementReport(CarbonImmutable $day): SettlementReport;
}
