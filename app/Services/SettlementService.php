<?php

namespace App\Services;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Payments\PaymentGatewayManager;
use App\Payments\SettlementLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The daily settlement comparison (decision 0009 Q12): our cash-ins and
 * cash-outs paid in a Manila day against the provider's report for that day,
 * matched by ref and kind, plus the day's webhook events that need a person.
 * Reads only; it decides nothing.
 *
 * @phpstan-type Mismatch array{ref: string, kind: string, problem: string, ours: int|null, theirs: int|null}
 * @phpstan-type WebhookProblem array{event_type: string, event_ref: string|null, error: string, attempts: int, created_at: string}
 * @phpstan-type Comparison array{totals: array{cash_in: array{ours: int, theirs: int}, payout: array{ours: int, theirs: int}}, mismatches: list<Mismatch>, webhook_problems: list<WebhookProblem>}
 */
class SettlementService
{
    public const MISSING_ON_PROVIDER = 'missing_on_provider';

    public const MISSING_ON_OURS = 'missing_on_ours';

    public const AMOUNT_DIFFERS = 'amount_differs';

    /** Our paid row has no provider ref to match; its ref is the row's ulid. */
    public const NO_REF = 'no_ref';

    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    /**
     * The start of the Manila day $date (Y-m-d), or of yesterday in Manila.
     */
    public static function day(?string $date = null): CarbonImmutable
    {
        $zone = (string) config('app.display_timezone');

        return $date === null
            ? CarbonImmutable::now($zone)->subDay()->startOfDay()
            : CarbonImmutable::createFromFormat('Y-m-d', $date, $zone)->startOfDay();
    }

    /**
     * @return list<SettlementLine>
     */
    public function report(PaymentProvider $provider, CarbonImmutable $day): array
    {
        return $this->gateways->for($provider)->settlementReport($day->startOfDay())->lines;
    }

    /**
     * @param  list<SettlementLine>|null  $theirs  the provider's report, when the caller already has it
     * @return Comparison
     */
    public function compare(PaymentProvider $provider, CarbonImmutable $day, ?array $theirs = null): array
    {
        $start = $day->startOfDay();
        $end = $start->addDay();
        $theirs ??= $this->report($provider, $day);

        $ours = [];
        $noRef = [];

        CashIn::query()
            ->where('paid_at', '>=', $start->utc())
            ->where('paid_at', '<', $end->utc())
            ->where('provider', $provider)
            ->where('status', CashInStatus::Paid)
            ->orderBy('id')
            ->get(['id', 'ulid', 'provider_ref', 'amount_charged_centavos'])
            ->each(function (CashIn $cashIn) use (&$ours, &$noRef): void {
                if ($cashIn->provider_ref === null) {
                    $noRef[] = ['ref' => $cashIn->ulid, 'kind' => 'cash_in', 'problem' => self::NO_REF, 'ours' => $cashIn->amount_charged_centavos, 'theirs' => null];
                } else {
                    $ours['cash_in:'.$cashIn->provider_ref] = $cashIn->amount_charged_centavos;
                }
            });

        CashOut::query()
            ->where('paid_at', '>=', $start->utc())
            ->where('paid_at', '<', $end->utc())
            ->where('provider', $provider)
            ->where('status', CashOutStatus::Paid)
            ->orderBy('id')
            ->get(['id', 'ulid', 'provider_ref', 'net_amount'])
            ->each(function (CashOut $cashOut) use (&$ours, &$noRef): void {
                if ($cashOut->provider_ref === null) {
                    $noRef[] = ['ref' => $cashOut->ulid, 'kind' => 'payout', 'problem' => self::NO_REF, 'ours' => $cashOut->net_amount * 100, 'theirs' => null];
                } else {
                    $ours['payout:'.$cashOut->provider_ref] = $cashOut->net_amount * 100;
                }
            });

        $provided = [];

        foreach ($theirs as $line) {
            $key = $line->kind.':'.$line->ref;
            $provided[$key] = ($provided[$key] ?? 0) + $line->grossCentavos;
        }

        $totals = [];

        foreach (SettlementLine::KINDS as $kind) {
            $sum = fn (array $amounts) => array_sum(array_filter($amounts, fn (string $key) => str_starts_with($key, $kind.':'), ARRAY_FILTER_USE_KEY));
            $unmatched = array_sum(array_column(array_filter($noRef, fn (array $row) => $row['kind'] === $kind), 'ours'));
            $totals[$kind] = ['ours' => (int) $sum($ours) + $unmatched, 'theirs' => (int) $sum($provided)];
        }

        $mismatches = $noRef;

        foreach (array_unique([...array_keys($ours), ...array_keys($provided)]) as $key) {
            [$kind, $ref] = explode(':', $key, 2);
            $mine = $ours[$key] ?? null;
            $their = $provided[$key] ?? null;
            $problem = match (true) {
                $their === null => self::MISSING_ON_PROVIDER,
                $mine === null => self::MISSING_ON_OURS,
                $mine !== $their => self::AMOUNT_DIFFERS,
                default => null,
            };

            if ($problem !== null) {
                $mismatches[] = ['ref' => $ref, 'kind' => $kind, 'problem' => $problem, 'ours' => $mine, 'theirs' => $their];
            }
        }

        usort($mismatches, fn (array $a, array $b) => [$a['kind'], $a['ref']] <=> [$b['kind'], $b['ref']]);

        return [
            'totals' => ['cash_in' => $totals['cash_in'], 'payout' => $totals['payout']],
            'mismatches' => $mismatches,
            'webhook_problems' => $this->webhookProblems($provider, $start, $end),
        ];
    }

    /**
     * The day's verified events that were closed with an error (they need a
     * person, not a retry) or are still open after the sweeper's last try.
     * Parsed fields only; an exception's text is reported as processing_error.
     *
     * @return list<WebhookProblem>
     */
    private function webhookProblems(PaymentProvider $provider, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return PaymentWebhook::query()
            ->where('provider', $provider)
            ->where('signature_valid', true)
            ->where('created_at', '>=', $start->utc())
            ->where('created_at', '<', $end->utc())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $closed) => $closed->whereNotNull('processed_at')->whereNotNull('error'))
                ->orWhere(fn (Builder $open) => $open->whereNull('processed_at')->where('attempts', '>=', ReprocessPaymentWebhooks::MAX_ATTEMPTS)))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'event_type', 'event_ref', 'error', 'attempts', 'created_at'])
            ->map(fn (PaymentWebhook $webhook) => [
                'event_type' => $webhook->event_type,
                'event_ref' => $webhook->event_ref,
                'error' => is_string($webhook->error) && preg_match('/\A[a-z_]{1,64}\z/', $webhook->error) === 1 ? $webhook->error : 'processing_error',
                'attempts' => $webhook->attempts,
                'created_at' => $webhook->created_at->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }
}
