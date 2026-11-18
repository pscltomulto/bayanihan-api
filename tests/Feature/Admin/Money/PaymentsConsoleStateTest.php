<?php

use App\Enums\CashOutStatus;
use App\Models\CashIn;
use Illuminate\Support\Carbon;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 15 (decision 0008 8a #1, 0009 Q3): the console's live and fake
| states. Not live keeps "Payments not live" (8b). Live counts real money per
| Manila day, and whenever the driver is the fake every money page carries the
| "FAKE PROVIDER — test money" badge.
|
| Contract assumed:
|   Dashboard: prop paymentsFake (bool, driver === fake) beside paymentsLive;
|     stats.cash_ins_today / cash_outs_today = points paid in the Manila day when
|     live; queues.failed_payouts.count = failed + held + stuck processing
|     (CashOut::stuckPayouts()), owner/admin only; owner decision N2 (9b fix
|     round 1): fraud_review and dormant_review holds are not counted (they
|     wait in the fraud and ID queues).
|   Cash pages and settlements: prop payments_fake beside payments_live.
|   GET /admin/cash-ins?status=paid|pending|failed|expired filters (prop filter);
|     each row carries webhooks: the provider events for its ref, parsed fields
|     only — [{event_type, error, processed_at, created_at}], never the payload.
|   The Vue pages render "FAKE PROVIDER — test money" behind payments_fake.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    $this->admin = AF::staff('admin');
});

function stateDashboard(string $role = 'admin'): array
{
    return AF::props(AF::get(AF::staff($role), '/admin'));
}

it('flags the fake provider on the dashboard and the money pages when live with the fake driver', function () {
    expect(stateDashboard()['paymentsFake'])->toBeTrue()
        ->and(stateDashboard()['paymentsLive'])->toBeTrue();

    foreach (['/admin/cash-ins', '/admin/cash-outs', '/admin/cash-outs?status=failed', '/admin/settlements'] as $uri) {
        $props = AF::props(AF::get($this->admin, $uri));
        expect($props['payments_fake'])->toBeTrue($uri)
            ->and($props['payments_live'])->toBeTrue($uri);
    }
});

it('does not flag a real driver as fake', function () {
    config(['bayanihan.payments.driver' => 'paymongo']);

    expect(stateDashboard()['paymentsFake'])->toBeFalse()
        ->and(AF::props(AF::get($this->admin, '/admin/cash-ins'))['payments_fake'])->toBeFalse();
});

it('keeps "Payments not live" with zero cash cards when not live', function () {
    PF::live(false);
    WF::paidCashIn(PF::tierOne(), 500);

    $props = stateDashboard();

    expect($props['paymentsLive'])->toBeFalse()
        ->and($props['stats']['cash_ins_today'])->toBe(0)
        ->and($props['stats']['cash_outs_today'])->toBe(0);
});

it('renders the fake badge on the dashboard, cash pages and settlements', function () {
    foreach (['Dashboard.vue', 'CashIns/Index.vue', 'CashOuts/Index.vue', 'Settlements/Index.vue'] as $file) {
        $page = (string) @file_get_contents(resource_path("js/Pages/Admin/{$file}"));
        expect(str_contains($page, 'FAKE PROVIDER — test money'))->toBeTrue("{$file} has no fake provider badge");
    }
});

it('counts points cashed in and paid out within the Manila day when live', function () {
    $this->travelTo(Carbon::parse('2026-11-16 15:59:59', 'UTC'));
    PF::checkoutEvent(PF::pendingCashIn(PF::tierOne(), 700))[0]->assertOk();
    $this->travelTo(Carbon::parse('2026-11-16 16:00:00', 'UTC'));
    PF::checkoutEvent(PF::pendingCashIn(PF::tierOne(), 300))[0]->assertOk();
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $paid = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_dash_1', 'outcome_unknown' => false, 'attempted_at' => now()]);
    PF::payoutEvent($paid)[0]->assertOk();
    $this->travelTo(Carbon::parse('2026-11-17 03:00:00', 'UTC'));

    $stats = stateDashboard('owner')['stats'];

    expect($stats['cash_ins_today'])->toBe(300)
        ->and($stats['cash_outs_today'])->toBe(1000);
});

it('counts failed, held and stuck payouts in the failed-payouts queue, but not the review holds (owner decision N2)', function () {
    RecordingGateway::install();
    [$user, $account] = PF::tierTwoWithAccount(9000);
    PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now(), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'dormant_review']);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subHours(4)]);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(10)]);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable']);
    PF::cashOutIn(CashOutStatus::Requested, $user, $account, 1000);

    $queue = stateDashboard('owner')['queues']['failed_payouts'];

    expect($queue['count'])->toBe(3)
        ->and($queue['url'])->toBe('/admin/cash-outs?status=failed');
});

it('keeps a held payout with no held_reason in the failed-payouts count and queue (fix round 2, K7)', function () {
    RecordingGateway::install();
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $unexplained = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => null]);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);

    $queue = stateDashboard('owner')['queues']['failed_payouts'];
    $listed = collect(AF::listOf(AF::props(AF::get(null, '/admin/cash-outs?status=failed')), 'cash_outs'))->pluck('ulid')->all();

    expect($queue['count'])->toBe(1)
        ->and($listed)->toBe([$unexplained->ulid]);
});

it('sends a moderator no money props on the dashboard when live', function () {
    WF::paidCashIn(PF::tierOne(), 500);
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);

    AF::assertNoKeys(AF::get(AF::staff('moderator'), '/admin'), AF::MONEY_KEYS);
});

// --- cash-ins page ----------------------------------------------------------------------

it('filters cash-ins by status', function (string $status) {
    $paid = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($paid)[0]->assertOk();
    $pending = PF::pendingCashIn(PF::tierOne(), 200);
    $failed = PF::pendingCashIn(PF::tierOne(), 300, ['status' => 'failed', 'failure_reason' => 'declined']);
    $ulids = ['paid' => $paid->ulid, 'pending' => $pending->ulid, 'failed' => $failed->ulid];

    $props = AF::props(AF::get($this->admin, "/admin/cash-ins?status={$status}"));

    expect(array_column(AF::listOf($props, 'cash_ins'), 'ulid'))->toBe([$ulids[$status]])
        ->and($props['filter'])->toBe($status);
})->with(['paid', 'pending', 'failed']);

it('lists each cash-in\'s provider events with parsed fields only', function () {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn, amount: 100)[0]->assertOk();
    PF::checkoutEvent($cashIn)[0]->assertOk();

    $response = AF::get($this->admin, '/admin/cash-ins');
    $row = collect(AF::listOf(AF::props($response), 'cash_ins'))->firstWhere('ulid', $cashIn->ulid);

    expect($row['webhooks'])->toHaveCount(2)
        ->and(array_keys($row['webhooks'][0]))->toEqualCanonicalizing(['event_type', 'error', 'processed_at', 'created_at'])
        ->and(collect($row['webhooks'])->pluck('error')->all())->toContain('amount_mismatch');
    AF::assertNoKeys($response, ['payload', 'signature_valid', 'account_number', 'account_name', 'legal_name']);
    expect(AF::propsJson($response))->not->toContain('"amount_centavos"');
});

it('shows the cash-in pages as not live but still lists rows when payments are off', function () {
    PF::live(false);
    $cashIn = CashIn::factory()->create(['user_id' => PF::tierOne()->id, 'points' => 100]);

    $props = AF::props(AF::get($this->admin, '/admin/cash-ins'));

    expect($props['payments_live'])->toBeFalse()
        ->and(array_column(AF::listOf($props, 'cash_ins'), 'ulid'))->toContain($cashIn->ulid);
});
