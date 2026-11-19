<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\NotificationKind;
use App\Enums\PaymentProvider;
use App\Exceptions\Domain\InvalidPayload;
use App\Exceptions\Domain\InvalidSignature;
use App\Jobs\ProcessPaymentWebhook;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\User;
use App\Notifications\AccountNotice;
use App\Payments\PaymentGateway;
use App\Payments\PaymentGatewayManager;
use App\Payments\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Provider webhooks: every request is stored (committed) before anything is
 * done with it, and a cash-in is credited only from a verified, stored event
 * (golden rule 9). Lock order: webhook row → cash-in or cash-out row → wallets (inside WalletService).
 */
class PaymentWebhookService
{
    public const MAX_BYTES = 64 * 1024;

    public const INVALID_PREFIX = 'invalid:';

    /** What webhooks:prune leaves in place of an old applied event's payload. */
    public const PRUNED_PAYLOAD = ['pruned' => true];

    /** The error of a payout event whose ref no cash-out held yet; it is applied once the ref is stored. */
    public const UNKNOWN_REF = 'unknown_ref';

    /** Start of a forged body kept for audit: 1,536 bytes = 2,048 characters of base64. */
    public const INVALID_BODY_BYTES = 1536;

    /** Invalid signatures stored per minute per IP; more are answered 429 and not stored. */
    public const INVALID_PER_MINUTE = 20;

    private const MAX_EVENT_ID = 100;

    private const CHECKOUT_FAILURE_REASONS = ['declined', 'cancelled'];

    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly WalletService $wallets,
        private readonly CashOutService $cashOuts,
    ) {}

    /**
     * @param  array<string, list<string|null>|string|null>  $headers
     *
     * @throws InvalidSignature|InvalidPayload after the request is stored
     * @throws ThrottleRequestsException for an invalid signature over INVALID_PER_MINUTE from $clientIp, not stored
     */
    public function receive(PaymentProvider $provider, PaymentGateway $gateway, string $raw, array $headers, ?string $clientIp = null): PaymentWebhook
    {
        $verified = $gateway->verifyWebhook($raw, $headers);
        $event = $this->parse($gateway, $raw);

        // Only a verified event may own a provider id, so a forgery cannot squat a real one (0009 Q11).
        if (! $verified) {
            if ($clientIp !== null && ! RateLimiter::attempt('payment-webhooks-invalid:'.$clientIp, self::INVALID_PER_MINUTE, fn () => true)) {
                throw new ThrottleRequestsException('Too Many Attempts.');
            }

            $this->store($provider, self::INVALID_PREFIX.Str::ulid(), $event->type ?? 'invalid', false, $this->bounded($raw, $event), $event?->ref, 'invalid_signature');

            throw new InvalidSignature;
        }

        if ($event === null) {
            $this->store($provider, self::INVALID_PREFIX.Str::ulid(), 'invalid', true, $this->bounded($raw, null), null, 'invalid_payload');

            throw new InvalidPayload;
        }

        try {
            $webhook = $this->store($provider, $event->id, $event->type, true, $this->payload($raw), $event->ref);
        } catch (UniqueConstraintViolationException) {
            $webhook = PaymentWebhook::query()->where('provider', $provider)->where('event_id', $event->id)->firstOrFail();

            if ($webhook->processed_at !== null) {
                return $webhook;
            }
        }

        try {
            ProcessPaymentWebhook::dispatch($webhook);
        } catch (Throwable $e) {
            // The event is stored; ReprocessPaymentWebhooks retries it. The provider still gets its 200.
            report($e);
        }

        return $webhook;
    }

    public function process(PaymentWebhook $webhook): void
    {
        $gateway = $this->gateways->for($webhook->provider);
        $unmatchedPayout = false;

        try {
            DB::transaction(function () use ($webhook, $gateway, &$unmatchedPayout): void {
                $webhook = PaymentWebhook::query()->whereKey($webhook->id)->lockForUpdate()->firstOrFail();

                // A payout event closed while its ref was still unknown was never applied (#27).
                $applied = $webhook->processed_at !== null && ! ($webhook->error === self::UNKNOWN_REF && str_starts_with($webhook->event_type, 'payout.'));

                if ($applied || ! $webhook->signature_valid || str_starts_with($webhook->event_id, self::INVALID_PREFIX)) {
                    return;
                }

                $event = $gateway->parseWebhook((string) json_encode($webhook->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                if (str_starts_with($event->type, 'payout.')) {
                    // Locked by primary key, then the ref re-checked: a locking read on the ref index deadlocks with a retry clearing it.
                    $cashOutId = $event->ref === null ? null : CashOut::query()->where('provider_ref', $event->ref)->value('id');
                    $cashOut = $cashOutId === null ? null : CashOut::query()->whereKey($cashOutId)->where('provider_ref', $event->ref)->lockForUpdate()->first();

                    if ($cashOut === null) {
                        $unmatchedPayout = true;

                        return;
                    }

                    $error = $cashOut->provider === $webhook->provider ? $this->applyPayout($cashOut, $event) : 'provider_mismatch';
                } else {
                    $error = str_starts_with($event->type, 'checkout.') ? $this->applyCheckout($webhook->provider, $event) : null;
                }

                $webhook->forceFill([
                    'processed_at' => now(),
                    'error' => $error,
                    'event_ref' => $this->ref($event->ref),
                ])->save();
            });
        } catch (Throwable $e) {
            PaymentWebhook::query()->whereKey($webhook->id)->update([
                'attempts' => DB::raw('LEAST(attempts + 1, 255)'),
                'error' => Str::limit($e::class.': '.$e->getMessage(), 1000),
            ]);
            $this->closeIfExhausted($webhook);

            throw $e;
        }

        if ($unmatchedPayout) {
            // The provider can answer before the payout job stores its ref, so the sweeper retries it instead of closing it.
            PaymentWebhook::query()->whereKey($webhook->id)->whereNull('processed_at')->update([
                'attempts' => DB::raw('LEAST(attempts + 1, 255)'),
                'error' => self::UNKNOWN_REF,
            ]);
            $this->closeIfExhausted($webhook);
        }
    }

    /**
     * An event that reached MAX_ATTEMPTS is closed, so the sweeper's
     * unprocessed range stays small, and reported for staff.
     */
    private function closeIfExhausted(PaymentWebhook $webhook): void
    {
        $closed = PaymentWebhook::query()->whereKey($webhook->id)->whereNull('processed_at')
            ->where('attempts', '>=', ReprocessPaymentWebhooks::MAX_ATTEMPTS)
            ->update(['processed_at' => now()]);

        if ($closed > 0) {
            report(new RuntimeException("Gave up on payment webhook {$webhook->id} ({$webhook->event_type}) after ".ReprocessPaymentWebhooks::MAX_ATTEMPTS.' attempts; it needs staff.'));
        }
    }

    /**
     * @return string|null an error code when the event needs a person, not a retry
     */
    private function applyPayout(CashOut $cashOut, WebhookEvent $event): ?string
    {
        if ($event->type === 'payout.failed') {
            if ($cashOut->status === CashOutStatus::Paid) {
                return 'failed_after_paid';
            }

            $this->cashOuts->fail($cashOut, $event->failureCode);

            return null;
        }

        if ($event->amountCentavos === null && in_array($cashOut->status, [CashOutStatus::Processing, CashOutStatus::Failed], true)) {
            // A driver contract breach, not a mismatch: thrown so the event stays open and is retried, then reported.
            throw new RuntimeException("payout.paid without an amount for cash-out {$cashOut->ulid}");
        }

        return match ($cashOut->status) {
            CashOutStatus::Paid => null,
            CashOutStatus::Reversed => 'paid_after_refund',
            CashOutStatus::Processing, CashOutStatus::Failed => $event->amountCentavos !== $cashOut->net_amount * 100
                ? 'amount_mismatch'
                : ($this->cashOuts->complete($cashOut, paidAt: $event->occurredAt) ? null : 'unexpected_status'),
            default => 'unexpected_status',
        };
    }

    /**
     * @return string|null an error code when the event needs a person, not a retry
     */
    private function applyCheckout(PaymentProvider $provider, WebhookEvent $event): ?string
    {
        $cashIn = $event->ref === null ? null : CashIn::query()->where('provider_ref', $event->ref)->lockForUpdate()->first();

        if ($cashIn === null || $cashIn->provider !== $provider) {
            return 'unknown_ref';
        }

        if ($cashIn->status === CashInStatus::Paid) {
            return null;
        }

        if ($event->type !== 'checkout.paid') {
            if ($cashIn->status === CashInStatus::Pending) {
                $expired = $event->type === 'checkout.expired';
                $cashIn->forceFill([
                    'status' => $expired ? CashInStatus::Expired : CashInStatus::Failed,
                    'failure_reason' => $expired ? 'expired' : (in_array($event->failureCode, self::CHECKOUT_FAILURE_REASONS, true) ? $event->failureCode : 'declined'),
                ])->save();
            }

            return null;
        }

        if ($event->amountCentavos !== $cashIn->amount_charged_centavos) {
            return 'amount_mismatch';
        }

        // An expired or failed checkout is still credited: the provider took the money (0009 D8).
        $cashIn->forceFill(['status' => CashInStatus::Paid, 'paid_at' => $event->occurredAt, 'failure_reason' => null])->save();
        $this->wallets->creditCashIn($cashIn);

        /** @var User $user */
        $user = $cashIn->user;
        $user->notify(new AccountNotice(
            NotificationKind::CashInPaid,
            'Points added',
            "{$cashIn->points} points from your {$cashIn->channel->label()} payment are now in your wallet.",
        ));

        return null;
    }

    private function parse(PaymentGateway $gateway, string $raw): ?WebhookEvent
    {
        try {
            $event = $gateway->parseWebhook($raw);
        } catch (InvalidPayload) {
            return null;
        }

        return strlen($event->id) > self::MAX_EVENT_ID ? null : $event;
    }

    /**
     * What is kept of a body that is never processed: the claimed id, the size and its start.
     *
     * @return array{claimed_id: string|null, bytes: int, truncated_base64: string}
     */
    private function bounded(string $raw, ?WebhookEvent $event): array
    {
        return [
            'claimed_id' => $event === null ? null : Str::limit($event->id, self::MAX_EVENT_ID, ''),
            'bytes' => strlen($raw),
            'truncated_base64' => base64_encode(substr($raw, 0, self::INVALID_BODY_BYTES)),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function payload(string $raw): array
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : ['unparsed_base64' => base64_encode($raw)];
    }

    private function ref(?string $ref): ?string
    {
        return $ref === null ? null : Str::limit($ref, 100, '');
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function store(PaymentProvider $provider, string $eventId, string $type, bool $signatureValid, array $payload, ?string $ref, ?string $closedWith = null): PaymentWebhook
    {
        $webhook = new PaymentWebhook;
        $webhook->forceFill([
            'provider' => $provider,
            'event_id' => $eventId,
            'event_type' => $type,
            'signature_valid' => $signatureValid,
            'payload' => $payload,
            'event_ref' => $this->ref($ref),
            'processed_at' => $closedWith === null ? null : now(),
            'error' => $closedWith,
        ])->save();

        return $webhook;
    }
}
