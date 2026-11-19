<?php

namespace App\Payments;

use App\Enums\PaymentProvider;
use App\Exceptions\Domain\InvalidPayload;
use App\Jobs\SendFakeWebhook;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;

/**
 * Stand-in provider for local, testing and staging (golden rule 11). Its
 * checkout page and payouts answer through signed webhooks sent over HTTP to
 * the app's own webhook route, so a cash-in is credited on the same path a
 * real provider will use. Payout outcome by the account number's last four
 * digits: 0000 definite failure, 1111 unknown (timeout), 2222 accepted then
 * payout.failed, anything else accepted then payout.paid. Its settlement
 * report is the paid events it sent, as the app received and verified them;
 * bayanihan.payments.fake.settlement_overrides (ref => null drops the line,
 * ref => centavos changes its amount) rehearses a mismatch on staging.
 */
class FakeGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'fake-signature';

    public const TOLERANCE_SECONDS = 300;

    public const CHECKOUT_MINUTES = 60;

    private const PAYOUT_MEMORY_DAYS = 30;

    public function createCheckout(CashIn $cashIn): Checkout
    {
        $this->secret();

        $base = $cashIn->points * 100;
        $tenths = (int) config('bayanihan.payments.fake.fee_percent_tenths');
        $amount = $base + intdiv($base * $tenths + 999, 1000);
        $ref = 'fake_chk_'.$cashIn->ulid;
        $expiresAt = $cashIn->expires_at === null
            ? CarbonImmutable::now()->addMinutes(self::CHECKOUT_MINUTES)
            : CarbonImmutable::instance($cashIn->expires_at);

        $url = URL::temporarySignedRoute('fake-gateway.checkout.show', $expiresAt, [
            'ref' => $ref,
            'amount' => $amount,
            'channel' => $cashIn->channel->value,
        ]);

        return new Checkout(ref: $ref, url: $url, amountChargedCentavos: $amount, expiresAt: $expiresAt);
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $secret = $this->secret();
        $header = $headers[self::SIGNATURE_HEADER] ?? null;
        $header = is_array($header) ? ($header[0] ?? null) : $header;

        if (! is_string($header) || preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $m) !== 1) {
            return false;
        }

        $age = CarbonImmutable::now()->getTimestamp() - (int) $m[1];

        if ($age < 0 || $age > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$m[1]}.{$rawBody}", $secret), $m[2]);
    }

    public function parseWebhook(string $rawBody): WebhookEvent
    {
        $body = json_decode($rawBody, true);

        if (! is_array($body) || array_is_list($body)
            || ! is_string($body['id'] ?? null) || $body['id'] === ''
            || ! is_string($body['type'] ?? null)
            || ! is_int($body['created'] ?? null)
            || ! is_array($body['data'] ?? null)) {
            throw new InvalidPayload;
        }

        $data = $body['data'];

        return new WebhookEvent(
            id: $body['id'],
            type: in_array($body['type'], WebhookEvent::TYPES, true) ? $body['type'] : WebhookEvent::OTHER,
            ref: is_string($data['ref'] ?? null) ? $data['ref'] : null,
            amountCentavos: is_int($data['amount_centavos'] ?? null) ? $data['amount_centavos'] : null,
            occurredAt: CarbonImmutable::createFromTimestampUTC($body['created']),
            failureCode: is_string($data['failure_code'] ?? null) ? $data['failure_code'] : null,
        );
    }

    public function sendPayout(CashOut $cashOut, string $idempotencyKey): PayoutResult
    {
        $this->secret();

        $result = match (substr($cashOut->account_number, -4)) {
            '0000' => new PayoutResult(status: 'failed', ref: null, failureCode: 'account_invalid'),
            '1111' => new PayoutResult(status: 'unknown', ref: null, failureCode: null),
            default => new PayoutResult(status: 'accepted', ref: 'fake_po_'.Str::ulid(), failureCode: null),
        };

        $cacheKey = 'fake-gateway:payout:'.hash('sha256', $idempotencyKey);
        /** @var array{0: string, 1: string|null, 2: string|null}|null $known */
        $known = Cache::get($cacheKey);

        if ($known !== null) {
            return new PayoutResult(status: $known[0], ref: $known[1], failureCode: $known[2]);
        }

        // Queued before the key is remembered: if queueing throws, a resend with this key sends the event.
        if ($result->status === 'accepted') {
            $failed = str_ends_with($cashOut->account_number, '2222');
            SendFakeWebhook::dispatch($failed ? 'payout.failed' : 'payout.paid', array_filter([
                'ref' => $result->ref,
                'amount_centavos' => $cashOut->net_amount * 100,
                'failure_code' => $failed ? 'account_closed' : null,
            ], fn (mixed $value) => $value !== null))->delay(now()->addSeconds(5));
        }

        if (! Cache::add($cacheKey, [$result->status, $result->ref, $result->failureCode], now()->addDays(self::PAYOUT_MEMORY_DAYS))) {
            /** @var array{0: string, 1: string|null, 2: string|null} $known */
            $known = Cache::get($cacheKey);

            return new PayoutResult(status: $known[0], ref: $known[1], failureCode: $known[2]);
        }

        return $result;
    }

    public function settlementReport(CarbonImmutable $day): SettlementReport
    {
        $this->secret();

        $start = $day->startOfDay();
        $end = $start->addDay();
        $overrides = (array) config('bayanihan.payments.fake.settlement_overrides', []);
        $lines = [];

        PaymentWebhook::query()
            ->where('provider', PaymentProvider::Fake)
            ->where('signature_valid', true)
            ->whereIn('event_type', ['checkout.paid', 'payout.paid'])
            ->where('event_id', 'not like', PaymentWebhookService::INVALID_PREFIX.'%')
            // A wide receipt window (columns are UTC): the event time below decides the day.
            ->whereBetween('created_at', [$start->subDay()->utc(), $end->addDay()->utc()])
            ->orderBy('id')
            ->each(function (PaymentWebhook $webhook) use ($start, $end, $overrides, &$lines): void {
                if ($webhook->payload === PaymentWebhookService::PRUNED_PAYLOAD) {
                    return;
                }

                $event = $this->parseWebhook((string) json_encode($webhook->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $kind = $event->type === 'checkout.paid' ? 'cash_in' : 'payout';

                if ($event->ref === null || $event->amountCentavos === null || $event->occurredAt->lt($start) || $event->occurredAt->gte($end) || isset($lines[$kind.':'.$event->ref])) {
                    return;
                }

                $gross = array_key_exists($event->ref, $overrides) ? $overrides[$event->ref] : $event->amountCentavos;

                if (! is_int($gross)) {
                    return;
                }

                $lines[$kind.':'.$event->ref] = new SettlementLine($event->ref, $kind, $gross, 0, $gross, $event->occurredAt);
            });

        return new SettlementReport(array_values($lines));
    }

    /**
     * "t={unix},v1={hex HMAC-SHA256 of "{t}.{raw body}"}", the value of the Fake-Signature header.
     */
    public function sign(string $rawBody, int $timestamp): string
    {
        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$rawBody}", $this->secret());
    }

    /**
     * Every operation goes through here, so the fake refuses to act in a
     * production environment however it was resolved, and never with an empty secret.
     */
    private function secret(): string
    {
        PaymentProvider::Fake->assertUsable();
        $secret = config('bayanihan.payments.fake.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            throw new LogicException('FAKE_GATEWAY_WEBHOOK_SECRET must be set to use the fake payment gateway.');
        }

        return $secret;
    }
}
