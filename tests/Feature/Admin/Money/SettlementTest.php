<?php

use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Jobs\CheckSettlements;
use App\Mail\SettlementMismatch;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Payments\FakeGateway;
use App\Payments\SettlementLine;
use App\Payments\SettlementReport;
use App\Services\CashOutService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Plan task 14, owner decision Q12 (decision 0009): the settlement comparison.
|
| Contract assumed:
|   PaymentGateway::settlementReport(CarbonImmutable $day): SettlementReport — $day is
|     the start of a Manila day; real drivers call the provider's report API or parse
|     its file. FakeGateway builds it from the verified fake checkout.paid and
|     payout.paid events whose event time falls in that Manila day.
|   App\Payments\SettlementReport(array $lines) with public readonly $lines;
|   App\Payments\SettlementLine(ref, kind 'cash_in'|'payout', grossCentavos,
|     feeCentavos, netCentavos, settledAt CarbonImmutable), public readonly properties.
|   App\Services\SettlementService::compare(PaymentProvider, CarbonImmutable $day):
|     our side = that provider's cash-ins with paid_at in the Manila day (gross =
|     amount_charged_centavos) and cash-outs with paid_at in the day (gross =
|     net_amount × 100), matched to the provider's lines by ref and kind.
|   GET /admin/settlements?day=Y-m-d (money.view; default yesterday, Manila) →
|     Admin/Settlements/Index, props:
|       day 'Y-m-d', provider, payments_live, payments_fake,
|       totals {cash_in: {ours, theirs}, payout: {ours, theirs}} (centavos),
|       mismatches [{ref, kind, problem, ours, theirs}] — problem one of
|         missing_on_provider, missing_on_ours, amount_differs; ours/theirs null when absent,
|       webhook_problems [{event_type, event_ref, error, attempts, created_at}] — verified
|         events of that Manila day closed with amount_mismatch, unknown_ref or
|         paid_after_refund, or still unprocessed after 10 attempts. Never the payload.
|   CheckSettlements (queued; daily 07:00 Manila, without overlapping, on one server):
|     compares yesterday and, only on a mismatch or a webhook problem, queues one
|     App\Mail\SettlementMismatch per active owner and admin. The mail carries refs and
|     amounts, never names, numbers or payloads.
*/

const SETTLE_DAY = '2026-11-16';

beforeEach(function () {
    PF::boot('webhooks.store');
    Mail::fake();
    $this->owner = AF::staff('owner');
    $this->admin = AF::staff('admin');
    $this->moderator = AF::staff('moderator');
    $this->inactive = AF::staff('admin', active: false);
});

/** A UTC instant inside SETTLE_DAY in Manila (10:00 Manila). */
function settleInDay(): Carbon
{
    return Carbon::parse('2026-11-16 02:00:00', 'UTC');
}

/**
 * A fake cash-in paid by a verified checkout.paid event at $at.
 */
function settledCashIn(Carbon $at, int $points = 500): CashIn
{
    test()->travelTo($at);
    $cashIn = PF::pendingCashIn(PF::tierOne(), $points);
    PF::checkoutEvent($cashIn)[0]->assertOk();

    return $cashIn->fresh();
}

/**
 * A fake cash-out paid by a verified payout.paid event at $at.
 */
function settledCashOut(Carbon $at, int $points = 1000): CashOut
{
    test()->travelTo($at);
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, $points, ['provider_ref' => 'rec_po_'.strtolower((string) Str::ulid()), 'outcome_unknown' => false, 'attempted_at' => now()->subMinutes(5)]);
    PF::payoutEvent($cashOut)[0]->assertOk();

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);

    return $cashOut->fresh();
}

function settleLine(CashIn|CashOut $record, ?int $gross = null): SettlementLine
{
    $cashIn = $record instanceof CashIn;
    $gross ??= $cashIn ? $record->amount_charged_centavos : $record->net_amount * 100;

    return new SettlementLine(
        ref: (string) $record->provider_ref,
        kind: $cashIn ? 'cash_in' : 'payout',
        grossCentavos: $gross,
        feeCentavos: 0,
        netCentavos: $gross,
        settledAt: CarbonImmutable::parse(SETTLE_DAY.' 12:00:00', 'Asia/Manila'),
    );
}

function settleReport(SettlementLine ...$lines): RecordingGateway
{
    $gateway = RecordingGateway::install();
    $gateway->report = new SettlementReport(array_values($lines));

    return $gateway;
}

/**
 * @return array<string, mixed>
 */
function settleProps(?string $day = SETTLE_DAY, string $role = 'admin'): array
{
    test()->travelTo(Carbon::parse('2026-11-17 01:00:00', 'UTC'));

    $response = AF::get(test()->{$role}, '/admin/settlements'.($day === null ? '' : "?day={$day}"));
    AF::assertPage($response, 'Admin/Settlements/Index');

    return AF::props($response);
}

function settleRun(): void
{
    test()->travelTo(Carbon::parse('2026-11-16 23:00:00', 'UTC'));
    app()->call([new CheckSettlements, 'handle']);
}

/**
 * @return Collection<int, SettlementMismatch>
 */
function settleMails(): Collection
{
    return Mail::sent(SettlementMismatch::class)->merge(Mail::queued(SettlementMismatch::class))->values();
}

// --- the comparison ---------------------------------------------------------------------

it('finds no mismatch on a day the fake provider settled exactly, and mails nobody', function () {
    $cashIn = settledCashIn(settleInDay());
    $cashOut = settledCashOut(settleInDay()->addHour());

    $props = settleProps();

    expect($props['day'])->toBe(SETTLE_DAY)
        ->and($props['mismatches'])->toBe([])
        ->and($props['webhook_problems'])->toBe([])
        ->and($props['totals']['cash_in'])->toBe(['ours' => $cashIn->amount_charged_centavos, 'theirs' => $cashIn->amount_charged_centavos])
        ->and($props['totals']['payout'])->toBe(['ours' => $cashOut->net_amount * 100, 'theirs' => $cashOut->net_amount * 100]);

    settleRun();
    expect(settleMails())->toBeEmpty();
});

it('reports a line dropped by the provider as missing on the provider', function () {
    $cashIn = settledCashIn(settleInDay());
    $cashOut = settledCashOut(settleInDay()->addHour());
    settleReport(settleLine($cashIn));

    $mismatches = settleProps()['mismatches'];

    expect($mismatches)->toBe([[
        'ref' => $cashOut->provider_ref, 'kind' => 'payout', 'problem' => 'missing_on_provider', 'ours' => $cashOut->net_amount * 100, 'theirs' => null,
    ]]);
});

it('reports an extra provider line as missing on ours', function () {
    $cashIn = settledCashIn(settleInDay());
    $extra = new SettlementLine(ref: 'fake_chk_not_ours', kind: 'cash_in', grossCentavos: 20500, feeCentavos: 0, netCentavos: 20500, settledAt: CarbonImmutable::parse(SETTLE_DAY.' 15:00:00', 'Asia/Manila'));
    settleReport(settleLine($cashIn), $extra);

    expect(settleProps()['mismatches'])->toBe([[
        'ref' => 'fake_chk_not_ours', 'kind' => 'cash_in', 'problem' => 'missing_on_ours', 'ours' => null, 'theirs' => 20500,
    ]]);
});

it('reports an amount that differs', function () {
    $cashIn = settledCashIn(settleInDay());
    settleReport(settleLine($cashIn, $cashIn->amount_charged_centavos - 100));

    $props = settleProps();

    expect($props['mismatches'])->toBe([[
        'ref' => $cashIn->provider_ref, 'kind' => 'cash_in', 'problem' => 'amount_differs', 'ours' => $cashIn->amount_charged_centavos, 'theirs' => $cashIn->amount_charged_centavos - 100,
    ]])
        ->and($props['totals']['cash_in'])->toBe(['ours' => $cashIn->amount_charged_centavos, 'theirs' => $cashIn->amount_charged_centavos - 100]);
});

it('reports our paid rows without a provider ref as no_ref by ulid, counts them in our totals and mails them (fix round 1, J5)', function () {
    $matched = settledCashIn(settleInDay());
    $this->travelTo(settleInDay());
    $cashIn = CashIn::factory()->create(['user_id' => PF::tierOne()->id, 'points' => 300, 'amount_charged_centavos' => 30750, 'provider' => PaymentProvider::Fake, 'status' => 'paid', 'paid_at' => now(), 'provider_ref' => null]);
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Paid, $user, $account, 1000, ['provider_ref' => null, 'paid_at' => now()]);
    settleReport(settleLine($matched));

    $props = settleProps();

    expect($props['mismatches'])->toBe([
        ['ref' => $cashIn->ulid, 'kind' => 'cash_in', 'problem' => 'no_ref', 'ours' => 30750, 'theirs' => null],
        ['ref' => $cashOut->ulid, 'kind' => 'payout', 'problem' => 'no_ref', 'ours' => $cashOut->net_amount * 100, 'theirs' => null],
    ])
        ->and($props['totals']['cash_in'])->toBe(['ours' => $matched->amount_charged_centavos + 30750, 'theirs' => $matched->amount_charged_centavos])
        ->and($props['totals']['payout'])->toBe(['ours' => $cashOut->net_amount * 100, 'theirs' => 0]);

    settleRun();
    $body = settleMails()->first()->render();
    expect($body)->toContain($cashIn->ulid)->toContain($cashOut->ulid)->toContain('no provider ref');
});

it('splits our side at 00:00 Manila (16:00 UTC)', function () {
    $late = settledCashIn(Carbon::parse('2026-11-16 15:59:59', 'UTC'));
    $next = settledCashIn(Carbon::parse('2026-11-16 16:00:00', 'UTC'));
    settleReport();

    $refs = array_column(settleProps()['mismatches'], 'ref');

    expect($refs)->toBe([$late->provider_ref])
        ->and($refs)->not->toContain($next->provider_ref);
});

it('compares yesterday in Manila by default and asks the provider for that day', function () {
    $gateway = settleReport();

    $props = settleProps(null);

    expect($props['day'])->toBe(SETTLE_DAY)
        ->and($gateway->reportDays)->toBe([SETTLE_DAY]);
});

it('ignores another provider\'s cash-ins on our side', function () {
    $this->travelTo(settleInDay());
    CashIn::factory()->create(['user_id' => PF::tierOne()->id, 'points' => 300, 'amount_charged_centavos' => 30750, 'provider' => PaymentProvider::Paymongo, 'status' => 'paid', 'paid_at' => now(), 'provider_ref' => 'pm_other_provider']);
    settleReport();

    expect(settleProps()['mismatches'])->toBe([]);
});

it('lists the day\'s webhook problems with parsed fields only, never the payload', function () {
    $this->travelTo(settleInDay());
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn, amount: 100)[0]->assertOk();
    settleReport();

    $props = settleProps();

    expect($props['webhook_problems'])->toHaveCount(1)
        ->and($props['webhook_problems'][0])->toMatchArray(['event_type' => 'checkout.paid', 'event_ref' => $cashIn->provider_ref, 'error' => 'amount_mismatch']);
    AF::assertNoKeys(AF::get($this->admin, '/admin/settlements?day='.SETTLE_DAY), ['payload', 'signature_valid', 'account_number', 'account_name', 'legal_name', 'phone']);
});

it('refuses the settlement page to a moderator with 403', function () {
    $this->travelTo(Carbon::parse('2026-11-17 01:00:00', 'UTC'));

    AF::assertForbidden(AF::get($this->moderator, '/admin/settlements?day='.SETTLE_DAY));
});

it('writes nothing when the page is opened', function () {
    settledCashIn(settleInDay());
    $before = AF::stateWith('cash_ins', 'cash_outs', 'payment_webhooks', 'ledger_entries');

    settleProps();

    expect(AF::stateWith('cash_ins', 'cash_outs', 'payment_webhooks', 'ledger_entries'))->toBe($before);
});

it('refuses today or a later day with a validation error (CR-L6)', function (string $day) {
    $this->travelTo(Carbon::parse('2026-11-17 01:00:00', 'UTC'));
    $gateway = settleReport();

    AF::get($this->admin, "/admin/settlements?day={$day}")->assertSessionHasErrors('day');

    expect($gateway->reportDays)->toBe([]);
})->with(['today in Manila' => '2026-11-17', 'tomorrow' => '2026-11-18']);

it('accepts yesterday in Manila as the latest day (CR-L6)', function () {
    $gateway = settleReport();

    expect(settleProps('2026-11-16')['day'])->toBe('2026-11-16')
        ->and($gateway->reportDays)->toBe(['2026-11-16']);
});

it('reuses a day\'s comparison for 10 minutes (CR-L6)', function () {
    $gateway = settleReport();
    settleProps();
    settleProps();

    expect($gateway->reportDays)->toBe([SETTLE_DAY]);

    $this->travelTo(Carbon::parse('2026-11-17 01:11:00', 'UTC'));
    AF::get($this->admin, '/admin/settlements?day='.SETTLE_DAY)->assertOk();

    expect($gateway->reportDays)->toBe([SETTLE_DAY, SETTLE_DAY]);
});

it('caches only the provider\'s report: a reprocess that closes a webhook problem drops it on the next load (fix round 2, K5)', function () {
    $this->travelTo(settleInDay());
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => false, 'attempted_at' => now()]);
    PF::event('payout.paid', ['ref' => 'rec_po_settle_k5', 'amount_centavos' => $cashOut->net_amount * 100])[0]->assertOk();
    PaymentWebhook::query()->where('event_ref', 'rec_po_settle_k5')->update(['attempts' => 10, 'processed_at' => now(), 'error' => 'unknown_ref']);
    $cashOut->forceFill(['provider_ref' => 'rec_po_settle_k5'])->save();
    $gateway = settleReport();

    expect(collect(settleProps()['webhook_problems'])->pluck('event_ref')->all())->toBe(['rec_po_settle_k5']);

    AF::assertFlashSuccess(AF::post($this->admin, "/admin/cash-outs/{$cashOut->ulid}/reprocess-events", ['reason' => 'Provider confirmed the payout'], '/admin/settlements?day='.SETTLE_DAY));
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);

    expect(settleProps()['webhook_problems'])->toBe([])
        ->and($gateway->reportDays)->toBe([SETTLE_DAY]);
});

it('serves a cached report from a store that serializes with no classes allowed, as Redis and the database store do (fix round 3, L1)', function () {
    config(['cache.stores.array.serialize' => true, 'cache.serializable_classes' => false]);
    Cache::forgetDriver('array');

    $this->travelTo(settleInDay());
    $matched = settledCashIn(settleInDay(), 500);
    $short = settledCashIn(settleInDay(), 700);
    $gateway = settleReport(settleLine($matched), settleLine($short, gross: 1000), new SettlementLine(
        ref: 'rec_ci_only_theirs',
        kind: 'cash_in',
        grossCentavos: 2500,
        feeCentavos: 50,
        netCentavos: 2450,
        settledAt: CarbonImmutable::parse(SETTLE_DAY.' 13:00:00', 'Asia/Manila'),
    ));

    $first = settleProps();
    $second = settleProps();

    expect($gateway->reportDays)->toBe([SETTLE_DAY])
        ->and($second['mismatches'])->toBe($first['mismatches'])
        ->and($second['totals'])->toBe($first['totals'])
        ->and(collect($first['mismatches'])->pluck('problem', 'ref')->all())->toBe([
            (string) $short->provider_ref => 'amount_differs',
            'rec_ci_only_theirs' => 'missing_on_ours',
        ])
        ->and($first['totals']['cash_in']['theirs'])->toBe($matched->amount_charged_centavos + 1000 + 2500);
});

it('throttles the settlements page at 30 a minute per staff member (Sec-L1)', function () {
    settleReport();
    $this->travelTo(Carbon::parse('2026-11-17 01:00:00', 'UTC'));

    foreach (range(1, 30) as $i) {
        AF::get($this->admin, '/admin/settlements?day='.SETTLE_DAY)->assertOk();
    }

    AF::get($this->admin, '/admin/settlements?day='.SETTLE_DAY)->assertStatus(429);
    AF::get($this->owner, '/admin/settlements?day='.SETTLE_DAY)->assertOk();
});

it('labels every webhook problem code on the settlements and cash-ins pages (CR-L4)', function () {
    $settlements = (string) file_get_contents(resource_path('js/Pages/Admin/Settlements/Index.vue'));
    $cashIns = (string) file_get_contents(resource_path('js/Pages/Admin/CashIns/Index.vue'));

    foreach (['amount_mismatch', 'unexpected_status', 'failed_after_paid', 'unknown_ref', 'paid_after_refund', 'processing_error'] as $code) {
        expect($settlements)->toMatch("/\\b{$code}:/");
    }
    expect($settlements)->toContain('amount does not match the payout')
        ->toContain('amount does not match the cash-in');
    foreach (['amount_mismatch', 'unknown_ref', 'processing_error'] as $code) {
        expect($cashIns)->toMatch("/\\b{$code}:/");
    }
});

// --- the fake's report ------------------------------------------------------------------

it('builds the fake report from that Manila day\'s verified paid events only', function () {
    $inDay = settledCashIn(settleInDay());
    $payout = settledCashOut(settleInDay()->addHour());
    settledCashIn(Carbon::parse('2026-11-16 16:30:00', 'UTC'));
    $this->travelTo(settleInDay());
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_forged', 'amount_centavos' => 99900, 'channel' => 'gcash']);
    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_wrong'))->assertStatus(401);

    $lines = app(FakeGateway::class)->settlementReport(CarbonImmutable::parse(SETTLE_DAY, 'Asia/Manila')->startOfDay())->lines;

    expect(collect($lines)->map(fn (SettlementLine $line) => [$line->ref, $line->kind, $line->grossCentavos])->sortBy(0)->values()->all())
        ->toBe(collect([
            [$inDay->provider_ref, 'cash_in', $inDay->amount_charged_centavos],
            [$payout->provider_ref, 'payout', $payout->net_amount * 100],
        ])->sortBy(0)->values()->all());
});

it('drops a line named in settlement_overrides from the fake report (CR-L8)', function () {
    $cashIn = settledCashIn(settleInDay());
    config(['bayanihan.payments.fake.settlement_overrides' => [$cashIn->provider_ref => null]]);

    expect(settleProps()['mismatches'])->toBe([[
        'ref' => $cashIn->provider_ref, 'kind' => 'cash_in', 'problem' => 'missing_on_provider', 'ours' => $cashIn->amount_charged_centavos, 'theirs' => null,
    ]]);
});

it('keeps the day\'s paid events in the fake report, from just after midnight to one that reached us hours late (CR-L8)', function () {
    $early = settledCashIn(Carbon::parse('2026-11-15 16:30:00', 'UTC'));
    $this->travelTo(Carbon::parse('2026-11-16 18:00:00', 'UTC'));
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_late_delivery', 'outcome_unknown' => false, 'attempted_at' => now()]);
    PF::event('payout.paid', ['ref' => 'rec_po_late_delivery', 'amount_centavos' => $cashOut->net_amount * 100], created: Carbon::parse('2026-11-16 15:30:00', 'UTC')->getTimestamp())[0]->assertOk();

    $lines = app(FakeGateway::class)->settlementReport(CarbonImmutable::parse(SETTLE_DAY, 'Asia/Manila')->startOfDay())->lines;

    expect(collect($lines)->map(fn (SettlementLine $line) => [$line->ref, $line->kind])->all())->toBe([[$early->provider_ref, 'cash_in'], ['rec_po_late_delivery', 'payout']]);
});

// --- the daily check and its mail -------------------------------------------------------

it('mails every active owner and admin once on a mismatch, and no moderator', function () {
    $cashIn = settledCashIn(settleInDay());
    settleReport();

    settleRun();

    $to = fn ($staff) => settleMails()->filter(fn (SettlementMismatch $mail) => $mail->hasTo($staff->email))->count();
    expect($to($this->owner))->toBe(1)
        ->and($to($this->admin))->toBe(1)
        ->and($to($this->moderator))->toBe(0)
        ->and($to($this->inactive))->toBe(0);
    Mail::assertQueued(SettlementMismatch::class, fn (SettlementMismatch $mail) => count($mail->to) === 1);
    expect(settleMails()->first()->render())->toContain($cashIn->provider_ref);
});

it('mails on a webhook problem even when the totals match', function () {
    $this->travelTo(settleInDay());
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn, amount: 100)[0]->assertOk();
    settleReport();

    settleRun();

    expect(settleMails())->toHaveCount(2);
});

it('puts refs and amounts in the mail, never names, numbers or payloads', function () {
    $this->travelTo(settleInDay());
    [$user, $account] = PF::tierTwoWithAccount(2000, '09175550144');
    $user->forceFill(['legal_name' => 'Rosa Maria Dumaguete', 'phone' => '+639175550133', 'display_name' => 'Rosa D.'])->save();
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_mail_1', 'outcome_unknown' => false, 'attempted_at' => now()]);
    app(CashOutService::class)->complete($cashOut, null, now());
    settleReport();

    settleRun();

    $body = settleMails()->first()->render();
    expect($body)->toContain('rec_po_mail_1')
        ->toMatch('/985/')
        ->not->toContain('Rosa Maria Dumaguete')
        ->not->toContain('Rosa D.')
        ->not->toContain('09175550144')
        ->not->toContain('5550144')
        ->not->toContain('+639175550133')
        ->not->toContain('"data"');
});

it('is a queued job scheduled daily at 07:00 Manila, without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === CheckSettlements::class);

    expect(is_subclass_of(CheckSettlements::class, ShouldQueue::class))->toBeTrue()
        ->and($event)->not->toBeNull('CheckSettlements is not scheduled');
    expect($event->nextRunDate()->setTimezone('Asia/Manila')->format('H:i'))->toBe('07:00')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('decides nothing and writes no admin log', function () {
    settledCashIn(settleInDay());
    settleReport();
    $before = AF::stateWith('cash_ins', 'cash_outs', 'payment_webhooks', 'ledger_entries');

    settleRun();

    expect(AF::stateWith('cash_ins', 'cash_outs', 'payment_webhooks', 'ledger_entries'))->toBe($before);
    expect(DB::table('admin_logs')->count())->toBe(0);
});
