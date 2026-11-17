<?php

namespace Tests\Support;

use App\Enums\PaymentProvider;
use App\Exceptions\Domain\PaymentProviderUnavailable;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Payments\Checkout;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Payments\PaymentGatewayManager;
use App\Payments\PayoutResult;
use App\Payments\SettlementReport;
use App\Payments\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Test double at the PaymentGateway boundary. Checkouts, signatures and event
 * parsing are the real FakeGateway's; createCheckout can be told to fail, and
 * sendPayout answers from a script (default: accepted) and records every key.
 * settlementReport answers $report when set (9b, plan task 14), else the fake's.
 *
 * Installed in place of the fake through PaymentGatewayManager::extend(), so
 * the manager still calls PaymentProvider::assertUsable() on every resolve.
 */
final class RecordingGateway implements PaymentGateway
{
    public int $checkoutCalls = 0;

    public bool $checkoutDown = false;

    public ?\Throwable $checkoutThrows = null;

    /** @var list<array{cash_out_id: int, key: string, transaction_level: int}> */
    public array $payouts = [];

    /**
     * DB::transactionLevel() at each createCheckout call: no lock may be held across a network call.
     *
     * @var list<int>
     */
    public array $checkoutTransactionLevels = [];

    public ?SettlementReport $report = null;

    /** @var list<string> Manila days (Y-m-d) asked for a settlement report */
    public array $reportDays = [];

    /** @var list<PayoutResult|\Throwable> */
    private array $script = [];

    public function __construct(private readonly FakeGateway $fake) {}

    public static function install(): self
    {
        $gateway = new self(app(FakeGateway::class));
        app(PaymentGatewayManager::class)->extend(PaymentProvider::Fake, fn () => $gateway);

        return $gateway;
    }

    /**
     * Answers for the next sendPayout calls, in order; a Throwable is thrown.
     */
    public function willAnswer(PayoutResult|\Throwable ...$answers): self
    {
        array_push($this->script, ...$answers);

        return $this;
    }

    public static function accepted(?string $ref = null): PayoutResult
    {
        return new PayoutResult(status: 'accepted', ref: $ref ?? 'rec_po_'.bin2hex(random_bytes(6)), failureCode: null);
    }

    public static function paid(?string $ref = null): PayoutResult
    {
        return new PayoutResult(status: 'paid', ref: $ref ?? 'rec_po_'.bin2hex(random_bytes(6)), failureCode: null);
    }

    public static function failed(string $code = 'account_invalid'): PayoutResult
    {
        return new PayoutResult(status: 'failed', ref: null, failureCode: $code);
    }

    public static function unknown(): PayoutResult
    {
        return new PayoutResult(status: 'unknown', ref: null, failureCode: null);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_column($this->payouts, 'key');
    }

    public function createCheckout(CashIn $cashIn): Checkout
    {
        $this->checkoutCalls++;
        $this->checkoutTransactionLevels[] = DB::transactionLevel();

        if ($this->checkoutDown) {
            throw new PaymentProviderUnavailable;
        }

        if ($this->checkoutThrows !== null) {
            throw $this->checkoutThrows;
        }

        return $this->fake->createCheckout($cashIn);
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return $this->fake->verifyWebhook($rawBody, $headers);
    }

    public function parseWebhook(string $rawBody): WebhookEvent
    {
        return $this->fake->parseWebhook($rawBody);
    }

    public function sendPayout(CashOut $cashOut, string $idempotencyKey): PayoutResult
    {
        $this->payouts[] = ['cash_out_id' => $cashOut->id, 'key' => $idempotencyKey, 'transaction_level' => DB::transactionLevel()];
        $answer = array_shift($this->script) ?? self::accepted();

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    public function settlementReport(CarbonImmutable $day): SettlementReport
    {
        $this->reportDays[] = $day->format('Y-m-d');

        return $this->report ?? $this->fake->settlementReport($day);
    }
}
