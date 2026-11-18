<?php

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 12 (console side) and task 15: Admin/CashOuts/Index with the
| payout actions. Each row says what staff may do with it now, computed on
| the server; ?status=failed is the failed-payouts queue, which since 9b also
| lists held cash-outs and stuck processing ones (CashOut::stuckPayouts()).
|
| Contract assumed, per row (besides the 8b fields):
|   held_reason     string|null
|   outcome_unknown bool
|   can_retry       failed with retry_count < limits.payout_max_retries, or
|                   processing + outcome_unknown attempted ≥ 30 minutes ago
|   can_refund      failed or held
|   can_release     held with held_reason provider_unavailable or dormant_review
|   can_reprocess   processing with a provider_ref (outcome known)
| and the page prop can_manage (payouts.manage). All can_* are false for a
| staff member linked to the row's user. No account number or name, ever.
*/

beforeEach(function () {
    PF::boot();
    RecordingGateway::install();
    $this->admin = AF::staff('admin');
});

/**
 * One cash-out per state the queue knows, for one user each.
 *
 * @return array<string, CashOut>
 */
function queueRows(): array
{
    $make = function (CashOutStatus $status, array $attributes = [], int $retryCount = 0) {
        [$user, $account] = PF::tierTwoWithAccount(2000, '0917'.random_int(1000000, 9999999));

        return PF::cashOutIn($status, $user, $account, 1000, $attributes + ['retry_count' => $retryCount]);
    };

    $fraudReview = $make(CashOutStatus::Held, ['held_reason' => 'fraud_review']);
    PF::fastCashOutFlag($fraudReview);

    return [
        'failed' => $make(CashOutStatus::Failed, ['failed_at' => now()->subHour(), 'failure_reason' => 'account_invalid', 'attempt' => 1]),
        'failed at the limit' => $make(CashOutStatus::Failed, ['failed_at' => now()->subHour(), 'failure_reason' => 'account_invalid', 'attempt' => 4], 3),
        'held provider_unavailable' => $make(CashOutStatus::Held, ['held_reason' => 'provider_unavailable']),
        'held dormant_review' => $make(CashOutStatus::Held, ['held_reason' => 'dormant_review']),
        'held frozen' => $make(CashOutStatus::Held, ['held_reason' => 'frozen']),
        'held fraud_review' => $fraudReview,
        'unknown, 4 hours' => $make(CashOutStatus::Processing, ['outcome_unknown' => true, 'attempted_at' => now()->subHours(4)]),
        'unknown, 45 minutes' => $make(CashOutStatus::Processing, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(45)]),
        'unknown, 10 minutes' => $make(CashOutStatus::Processing, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(10)]),
        'accepted, 4 hours' => $make(CashOutStatus::Processing, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_q_stuck', 'attempted_at' => now()->subHours(4)]),
        'accepted, 10 minutes' => $make(CashOutStatus::Processing, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_q_fresh', 'attempted_at' => now()->subMinutes(10)]),
        'requested' => $make(CashOutStatus::Requested),
        'paid' => $make(CashOutStatus::Paid, ['paid_at' => now()]),
        'reversed' => $make(CashOutStatus::Reversed, ['reversed_at' => now()]),
    ];
}

/**
 * @return array<string, array<string, mixed>> rows of the page keyed by ulid
 */
function queueProps(string $uri = '/admin/cash-outs'): array
{
    return collect(AF::listOf(AF::props(AF::get(null, $uri)), 'cash_outs'))->keyBy('ulid')->all();
}

it('computes what staff may do with each row (:dataset)', function (string $state, bool $retry, bool $refund, bool $release, bool $reprocess) {
    $rows = queueRows();
    AF::actingAs($this->admin);

    $row = queueProps()[$rows[$state]->ulid];

    expect([$row['can_retry'], $row['can_refund'], $row['can_release'], $row['can_reprocess']])->toBe([$retry, $refund, $release, $reprocess]);
})->with([
    //                              retry  refund release reprocess
    'failed' => ['failed', true, true, false, false],
    'failed at the limit' => ['failed at the limit', false, true, false, false],
    'held provider_unavailable' => ['held provider_unavailable', false, true, true, false],
    'held dormant_review' => ['held dormant_review', false, true, true, false],
    'held frozen' => ['held frozen', false, true, false, false],
    'held fraud_review' => ['held fraud_review', false, true, false, false],
    'unknown, 4 hours' => ['unknown, 4 hours', true, false, false, false],
    'unknown, 45 minutes' => ['unknown, 45 minutes', true, false, false, false],
    'unknown, 10 minutes' => ['unknown, 10 minutes', false, false, false, false],
    'accepted, 4 hours' => ['accepted, 4 hours', false, false, false, true],
    'requested' => ['requested', false, false, false, false],
    'paid' => ['paid', false, false, false, false],
    'reversed' => ['reversed', false, false, false, false],
]);

it('offers no refund of a payout that failed less than 30 minutes ago and says when it can be refunded (fix round 1, J2)', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $failedAt = now()->subMinutes(10)->startOfSecond();
    $fresh = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => $failedAt, 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    $old = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now()->subMinutes(30), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    AF::actingAs($this->admin);
    $props = queueProps();

    expect($props[$fresh->ulid]['can_refund'])->toBeFalse()
        ->and($props[$fresh->ulid]['refund_available_at'])->toBe($failedAt->copy()->addMinutes(30)->toIso8601ZuluString())
        ->and($props[$old->ulid]['can_refund'])->toBeTrue()
        ->and($props[$old->ulid]['refund_available_at'])->toBeNull();
    expect((string) file_get_contents(resource_path('js/Pages/Admin/CashOuts/Index.vue')))->toContain('refund_available_at');
});

it('offers no retry of a payout that failed less than 30 minutes ago and says when it can be retried (fix round 2, K1)', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $failedAt = now()->subMinutes(10)->startOfSecond();
    $fresh = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => $failedAt, 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    $old = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now()->subMinutes(30), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    AF::actingAs($this->admin);
    $props = queueProps();

    expect($props[$fresh->ulid]['can_retry'])->toBeFalse()
        ->and($props[$fresh->ulid]['retry_available_at'])->toBe($failedAt->copy()->addMinutes(30)->toIso8601ZuluString())
        ->and($props[$old->ulid]['can_retry'])->toBeTrue()
        ->and($props[$old->ulid]['retry_available_at'])->toBeNull();
    expect((string) file_get_contents(resource_path('js/Pages/Admin/CashOuts/Index.vue')))
        ->toContain('v-else-if="row.retry_available_at"')
        ->toContain('Retry from <ManilaTime :value="row.retry_available_at" />');
});

it('offers no refund of a hold whose payout failed less than 30 minutes ago (fix round 2, K2)', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $failedAt = now()->subMinutes(10)->startOfSecond();
    $held = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable', 'failed_at' => $failedAt, 'attempt' => 1, 'retry_count' => 1]);
    AF::actingAs($this->admin);
    $props = queueProps();

    expect($props[$held->ulid]['can_refund'])->toBeFalse()
        ->and($props[$held->ulid]['refund_available_at'])->toBe($failedAt->copy()->addMinutes(30)->toIso8601ZuluString())
        ->and($props[$held->ulid]['can_release'])->toBeTrue();
});

/**
 * A fraud_review hold of a new user, with its fast cash-out flag.
 */
function reviewHold(string $flag, bool $frozen = false): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);
    PF::fastCashOutFlag($cashOut, $flag);
    if ($frozen) {
        WF::freezeCashOut($user);
    }

    return $cashOut;
}

it('reads a page of fraud_review holds in as many queries as a page of one (fix round 2, K6)', function () {
    AF::actingAs($this->admin);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        queueProps();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $open = reviewHold('open');
    queueProps();
    $one = $queries();

    $released = reviewHold('actioned');
    $frozen = reviewHold('actioned', frozen: true);
    reviewHold('open');
    $many = $queries();
    $props = queueProps();

    expect($many)->toBe($one)
        ->and($props[$open->ulid]['can_release'])->toBeFalse()
        ->and($props[$released->ulid]['can_release'])->toBeTrue()
        ->and($props[$frozen->ulid]['can_release'])->toBeFalse();
});

it('sends failed_at for the queue and keys the same-day target on created_at (CR-L5)', function () {
    $rows = queueRows();
    AF::actingAs($this->admin);
    $props = queueProps('/admin/cash-outs?status=failed');

    expect($props[$rows['failed']->ulid]['failed_at'])->toBe($rows['failed']->failed_at->toIso8601ZuluString())
        ->and($props[$rows['held frozen']->ulid]['failed_at'])->toBeNull();
    expect((string) file_get_contents(resource_path('js/Pages/Admin/CashOuts/Index.vue')))
        ->toContain(':value="row.failed_at"')
        ->toContain('manilaDay.format(new Date(row.created_at)) < today');
});

it('reads the retry limit for can_retry from limits.payout_max_retries', function () {
    $rows = queueRows();
    W::setSetting('limits', 'payout_max_retries', 4);
    AF::actingAs($this->admin);

    expect(queueProps()[$rows['failed at the limit']->ulid]['can_retry'])->toBeTrue();
});

it('sends the held reason and the unknown-outcome mark with each row', function () {
    $rows = queueRows();
    AF::actingAs($this->admin);
    $props = queueProps();

    expect($props[$rows['held provider_unavailable']->ulid]['held_reason'])->toBe('provider_unavailable')
        ->and($props[$rows['held provider_unavailable']->ulid]['status'])->toBe('held')
        ->and($props[$rows['failed']->ulid]['held_reason'])->toBeNull()
        ->and($props[$rows['unknown, 4 hours']->ulid]['outcome_unknown'])->toBeTrue()
        ->and($props[$rows['accepted, 4 hours']->ulid]['outcome_unknown'])->toBeFalse();
});

it('lists failed, held and stuck processing cash-outs in the failed-payouts queue, and nothing else (review holds excluded: owner decision N2)', function () {
    $rows = queueRows();
    AF::actingAs($this->admin);

    $listed = array_keys(queueProps('/admin/cash-outs?status=failed'));

    expect($listed)->toEqualCanonicalizing(array_map(fn (string $state) => $rows[$state]->ulid, [
        'failed', 'failed at the limit',
        'held provider_unavailable', 'held frozen',
        'unknown, 4 hours', 'accepted, 4 hours',
    ]));
});

it('still lists the fraud_review and dormant_review holds under all cash-outs (owner decision N2)', function () {
    $rows = queueRows();
    AF::actingAs($this->admin);

    $all = queueProps();

    expect($all)->toHaveKeys([$rows['held fraud_review']->ulid, $rows['held dormant_review']->ulid])
        ->and($all[$rows['held fraud_review']->ulid]['status'])->toBe('held')
        ->and($all[$rows['held dormant_review']->ulid]['status'])->toBe('held');
});

it('tells the page whether the staff member may manage payouts', function (string $role) {
    expect(AF::props(AF::get(AF::staff($role), '/admin/cash-outs'))['can_manage'])->toBeTrue();
})->with(['owner', 'admin']);

it('offers no action on a row of the staff member\'s own linked account', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $own = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now(), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    $linked = AF::staff('admin', linked: $user);
    AF::actingAs($linked);

    $row = queueProps()[$own->ulid];

    expect([$row['can_retry'], $row['can_refund'], $row['can_release'], $row['can_reprocess']])->toBe([false, false, false, false]);
});

it('keeps account numbers and names off the cash-out pages', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000, '09175550199');
    $user->forceFill(['legal_name' => 'Lorna Bautista Cadiz'])->save();
    PF::cashOutIn(CashOutStatus::Held, $user, $account->fresh(), 1000, ['held_reason' => 'provider_unavailable', 'account_name' => 'Lorna Bautista Cadiz']);

    foreach (['/admin/cash-outs', '/admin/cash-outs?status=failed'] as $uri) {
        $response = AF::get($this->admin, $uri);
        AF::assertNoKeys($response, ['account_number', 'account_name', 'legal_name', 'request_key']);
        expect(AF::propsJson($response))->not->toContain('09175550199')->not->toContain('5550199')->not->toContain('Lorna Bautista Cadiz');
    }
});

it('renders the retry, refund and release actions with a reason, and the held and unknown-outcome badges', function () {
    $page = (string) @file_get_contents(resource_path('js/Pages/Admin/CashOuts/Index.vue'));

    expect($page)->toContain('Retry payout')
        ->toContain('Refund')
        ->toContain('Release')
        ->toContain('reason')
        ->toContain('can_retry')
        ->toContain('can_refund')
        ->toContain('can_release')
        ->not->toContain('Phase 9')
        ->toMatch('/outcome unknown\s*—\s*check with the provider/i')
        ->toMatch('/\bheld\b/i');
});
