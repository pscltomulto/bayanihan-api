<?php

use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Exceptions\Domain\CashOutNotRefundableYet;
use App\Exceptions\Domain\CashOutNotRetryableYet;
use App\Jobs\ProcessCashOut;
use App\Models\AdminUser;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\Admin\PayoutAdminService;
use App\Services\CashOutService;
use App\Services\PaymentWebhookService;
use App\Services\SettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 12 (Q8, Q10, Q16; decision 0009 #39, #48, #49; owner O6, O9;
| review R2): staff retry, refund, release and reprocess a payout from the
| console. Ability payouts.manage (owner, admin); a moderator gets the 403
| Admin/Error page. Every write needs a password confirmed in the last 15
| minutes (step-up) except reprocess, and refuses a staff member linked to
| the cash-out's user (403 ADMIN_SELF_ACTION).
|
| Contract assumed (routes under /admin, body {reason} required, redirect back
| with flash.success; a domain refusal redirects back with flash.error.code):
|   POST cash-outs/{ulid}/retry              admin.cash-outs.retry
|     App\Services\Admin\PayoutAdminService::retry(AdminUser, CashOut, string $reason)
|     failed (definite) with retry_count < limits.payout_max_retries → requested,
|       retry_count + 1, attempt unchanged (fail() already moved it, so the next
|       key is new); processing + outcome_unknown attempted 30 minutes ago or more
|       → resend: status, attempt and retry_count unchanged (same provider key);
|       anything else → 409 CASH_OUT_NOT_RETRYABLE; frozen wallet → 409
|       CASH_OUT_FROZEN. One payout_retry log on the cash-out (before/after:
|       status, attempt, retry_count). ProcessCashOut queued after commit.
|   POST cash-outs/{ulid}/refund             admin.cash-outs.refund
|     failed|held (any held_reason) → reversed, reversed_at, one reversal group,
|       cash_out_failed notice; one payout_refund log per cash-out (amount =
|       points, before {status}, after {status: reversed}); any other status
|       (processing even with an unknown outcome, paid, reversed, requested)
|       → 409 INVALID_TRANSITION.
|   POST cash-outs/{ulid}/release            admin.cash-outs.release
|     held with held_reason provider_unavailable or dormant_review → requested,
|       held_reason null, queued after commit; one payout_release log per
|       cash-out (before {status: held, held_reason}, after {status: requested});
|       other holds (frozen, suspended, fraud_review) and other statuses → 409
|       INVALID_TRANSITION.
|   A dormant_review release or refund acts on ALL the user's dormant_review
|     cash-outs in one transaction and clears users.dormant_review_required_at
|     first (else the claim would hold them again).
|   POST cash-outs/{ulid}/reprocess-events   admin.cash-outs.reprocess-events
|     a processing cash-out with a provider_ref: reopens its provider's payout.*
|       events with that event_ref (processed_at null, attempts 0) and queues
|       them; one payout_reprocess log (after {events: n}); any other cash-out
|       → 409 INVALID_TRANSITION.
|   New AdminAction cases payout_release, payout_reprocess.
*/

const PAYOUT_REASON = 'Checked with the provider by phone';

beforeEach(function () {
    PF::boot('webhooks.store');
    AF::confirmPassword();
    $this->gateway = RecordingGateway::install();
    $this->admin = AF::staff('admin');
});

/**
 * @return array{0: User, 1: PayoutAccount}
 */
function payoutUser(int $points = 3000): array
{
    return PF::tierTwoWithAccount($points);
}

/**
 * A cash-out that failed definitely once through the real job (key :0, attempt 1).
 *
 * @return array{0: User, 1: CashOut}
 */
function definitelyFailed(int $points = 1000): array
{
    [$user, $account] = payoutUser();
    $cashOut = PF::requestedCashOut($user, $account, $points);
    test()->gateway->willAnswer(RecordingGateway::failed('account_invalid'));
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);
    $cashOut->forceFill(['failed_at' => now()->subMinutes(30)])->save();

    return [$user, $cashOut->fresh()];
}

function payoutAction(?AdminUser $staff, CashOut $cashOut, string $action, array $body = ['reason' => PAYOUT_REASON]): TestResponse
{
    return AF::post($staff, "/admin/cash-outs/{$cashOut->ulid}/{$action}", $body, '/admin/cash-outs?status=failed');
}

function payoutState(): array
{
    return AF::stateWith('cash_outs', 'ledger_entries', 'payment_webhooks')
        + ['dormant' => DB::table('users')->orderBy('id')->pluck('dormant_review_required_at', 'id')->all()];
}

function payoutLogsOf(string $action): array
{
    return AF::logs($action)->all();
}

function payoutFlash(TestResponse $response): ?string
{
    $response->assertRedirect();
    $response->assertSessionHasNoErrors();
    $flash = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash'];
    expect($flash['error'] ?? null)->toBeNull();

    return $flash['success'] ?? null;
}

// --- retry ------------------------------------------------------------------------------

it('retries a definite failure under the limit: requested, retry_count + 1, one payout_retry log, queued after commit', function () {
    [, $cashOut] = definitelyFailed();
    Queue::fake();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    $after = $cashOut->fresh();
    expect($after->status)->toBe(CashOutStatus::Requested)
        ->and($after->retry_count)->toBe(1)
        ->and($after->attempt)->toBe(1);
    Queue::assertPushed(ProcessCashOut::class, 1);
    $log = AF::assertLogged($this->admin, 'payout_retry', $cashOut,
        ['status' => 'failed', 'attempt' => 1, 'retry_count' => 0],
        ['status' => 'requested', 'attempt' => 1, 'retry_count' => 1]);
    expect($log->reason)->toBe(PAYOUT_REASON);
});

it('sends a definite retry with a new provider key and pays it once', function () {
    [$user, $cashOut] = definitelyFailed();
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_retry_paid'));

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    $after = $cashOut->fresh();
    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:1"])
        ->and($after->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($after, ['cash_out_fee']))->toHaveCount(1)
        ->and(PF::groupsOfType($after, ['cash_out_reversal']))->toBe([])
        ->and(WF::groupSum(PF::groupsOfType($after, ['cash_out_fee'])[0]))->toBe(-$after->net_amount)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(0)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(1);
    PF::assertLedgerClean();
});

it('refuses a retry once retry_count reaches limits.payout_max_retries, writing nothing', function () {
    [, $cashOut] = definitelyFailed();
    $cashOut->forceFill(['retry_count' => 3])->save();
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_NOT_RETRYABLE');

    expect(payoutState())->toBe($before)
        ->and($this->gateway->payouts)->toHaveCount(1);
});

it('reads the retry limit from limits.payout_max_retries', function () {
    [, $cashOut] = definitelyFailed();
    $cashOut->forceFill(['retry_count' => 3])->save();
    W::setSetting('limits', 'payout_max_retries', 4);
    Queue::fake();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    expect($cashOut->fresh()->retry_count)->toBe(4);
});

it('refuses the same retry twice: the second click finds it no longer failed', function () {
    [, $cashOut] = definitelyFailed();
    Queue::fake();
    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_NOT_RETRYABLE');

    expect(payoutState())->toBe($before)
        ->and($cashOut->fresh()->retry_count)->toBe(1);
    Queue::assertPushed(ProcessCashOut::class, 1);
});

it('refuses a staff retry of a payout that failed 29 minutes ago with CASH_OUT_NOT_RETRYABLE_YET, writing and sending nothing (fix round 2, K1)', function () {
    [, $cashOut] = definitelyFailed();
    $failedAt = now()->subMinutes(29)->startOfSecond();
    $cashOut->forceFill(['failed_at' => $failedAt])->save();
    Queue::fake();
    $before = payoutState();

    $response = payoutAction($this->admin, $cashOut, 'retry');

    $response->assertRedirect();
    $flash = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['error'] ?? null;
    expect($flash['code'] ?? null)->toBe('CASH_OUT_NOT_RETRYABLE_YET')
        ->and($flash['message'] ?? '')->not->toBe('')
        ->and($flash['errors'] ?? null)->toBe(['available_at' => $failedAt->copy()->addMinutes(30)->toIso8601ZuluString()])
        ->and(payoutState())->toBe($before)
        ->and(AF::writes('payout_retry'))->toBe(0)
        ->and($this->gateway->payouts)->toHaveCount(1);
    Queue::assertNothingPushed();
});

it('names when a just-failed payout can be retried (fix round 2, K1)', function () {
    [, $cashOut] = definitelyFailed();
    $failedAt = now()->subMinutes(29)->startOfSecond();
    $cashOut->forceFill(['failed_at' => $failedAt])->save();

    try {
        app(PayoutAdminService::class)->retry($this->admin, $cashOut->fresh(), PAYOUT_REASON);
        $this->fail('Expected CashOutNotRetryableYet');
    } catch (CashOutNotRetryableYet $e) {
        expect($e->status())->toBe(409)
            ->and($e->errors())->toBe(['available_at' => $failedAt->copy()->addMinutes(30)->toIso8601ZuluString()]);
    }
});

it('retries a payout that failed 30 minutes ago and sends it with a new key (fix round 2, K1)', function () {
    [, $cashOut] = definitelyFailed();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_after_wait'));

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->fresh()->retry_count)->toBe(1)
        ->and($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:1"]);
    AF::assertLogged($this->admin, 'payout_retry', $cashOut,
        ['status' => 'failed', 'attempt' => 1, 'retry_count' => 0],
        ['status' => 'requested', 'attempt' => 1, 'retry_count' => 1]);
});

it('resends an unknown outcome attempted 30 minutes ago with the same key, keeping retry_count', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(30), 'attempt' => 0, 'retry_count' => 0]);
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_resend_1'));

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    $after = $cashOut->fresh();
    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0"])
        ->and($after->retry_count)->toBe(0)
        ->and($after->attempt)->toBe(0)
        ->and($after->status)->toBe(CashOutStatus::Processing)
        ->and($after->provider_ref)->toBe('rec_po_resend_1');
    AF::assertLogged($this->admin, 'payout_retry', $cashOut, ['status' => 'processing', 'attempt' => 0, 'retry_count' => 0], ['status' => 'processing', 'attempt' => 0, 'retry_count' => 0]);
    PF::assertLedgerClean();
});

it('refuses to resend an unknown outcome attempted less than 30 minutes ago', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(29)]);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_NOT_RETRYABLE');

    expect(payoutState())->toBe($before)
        ->and($this->gateway->payouts)->toBe([]);
});

it('refuses to retry a cash-out that is :dataset', function (CashOutStatus $status, array $attributes) {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn($status, $user, $account, 1000, $attributes);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_NOT_RETRYABLE');

    expect(payoutState())->toBe($before)
        ->and($this->gateway->payouts)->toBe([]);
})->with([
    'requested' => [CashOutStatus::Requested, []],
    'accepted by the provider' => [CashOutStatus::Processing, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_accepted_9', 'attempted_at' => now()->subHours(5)]],
    'held' => [CashOutStatus::Held, ['held_reason' => 'provider_unavailable']],
]);

it('refuses to retry for a frozen wallet with CASH_OUT_FROZEN, writing nothing', function () {
    [$user, $cashOut] = definitelyFailed();
    WF::freezeCashOut($user);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_FROZEN');

    expect(payoutState())->toBe($before);
});

it('rolls back a retry and its log together when it fails after the log write, and queues nothing', function () {
    [, $cashOut] = definitelyFailed();
    Queue::fake();
    $before = payoutState();
    AF::failAfterLog();

    payoutAction($this->admin, $cashOut, 'retry')->assertStatus(500);

    expect(payoutState())->toBe($before);
    Queue::assertNotPushed(ProcessCashOut::class);
});

// --- a retried attempt's old provider ref (fix round 1, J1) -----------------------------

/**
 * A cash-out the provider accepted as rec_po_first and then failed by event
 * (definite: attempt 1, the ref kept on the failed row).
 *
 * @return array{0: User, 1: CashOut}
 */
function failedByEvent(): array
{
    [$user, $account] = payoutUser();
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    test()->gateway->willAnswer(RecordingGateway::accepted('rec_po_first'));
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    PF::payoutEvent($cashOut->fresh(), 'payout.failed', 'account_closed')[0]->assertOk();

    $failed = $cashOut->fresh();
    expect($failed->status)->toBe(CashOutStatus::Failed)
        ->and($failed->provider_ref)->toBe('rec_po_first')
        ->and($failed->attempt)->toBe(1);
    $failed->forceFill(['failed_at' => now()->subMinutes(30)])->save();

    return [$user, $failed->fresh()];
}

/**
 * Processes a payout event until the sweeper would stop retrying it.
 */
function exhaustEvent(string $eventId): PaymentWebhook
{
    for ($i = 0; $i < 20 && PaymentWebhook::query()->where('event_id', $eventId)->value('processed_at') === null; $i++) {
        app(PaymentWebhookService::class)->process(PaymentWebhook::query()->where('event_id', $eventId)->sole());
    }

    return PaymentWebhook::query()->where('event_id', $eventId)->sole();
}

it('clears the old provider ref on a definite retry and keeps it in the payout_retry log', function () {
    [, $cashOut] = failedByEvent();
    Queue::fake();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));

    expect($cashOut->fresh()->provider_ref)->toBeNull()
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Requested);
    $log = AF::assertLogged($this->admin, 'payout_retry', $cashOut,
        ['status' => 'failed', 'attempt' => 1, 'retry_count' => 0, 'provider_ref' => 'rec_po_first'],
        ['status' => 'requested', 'attempt' => 1, 'retry_count' => 1]);
    expect($log->after)->not->toHaveKey('provider_ref');
});

it('never applies the old attempt\'s late events to the retried attempt: they end as unknown_ref webhook problems', function () {
    [$user, $cashOut] = failedByEvent();
    $this->gateway->willAnswer(RecordingGateway::unknown());
    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));
    $inFlight = $cashOut->fresh();
    expect($inFlight->status)->toBe(CashOutStatus::Processing)
        ->and($inFlight->outcome_unknown)->toBeTrue()
        ->and($inFlight->provider_ref)->toBeNull();
    $ledger = DB::table('ledger_entries')->count();

    $late = [
        PF::event('payout.paid', ['ref' => 'rec_po_first', 'amount_centavos' => $cashOut->net_amount * 100], 'evt_late_paid'),
        PF::event('payout.failed', ['ref' => 'rec_po_first', 'failure_code' => 'account_closed'], 'evt_late_failed'),
    ];
    foreach ($late as [$response]) {
        $response->assertOk();
    }

    $after = $cashOut->fresh();
    expect($after->status)->toBe(CashOutStatus::Processing)
        ->and($after->attempt)->toBe(1)
        ->and($after->retry_count)->toBe(1)
        ->and($after->provider_ref)->toBeNull()
        ->and($after->paid_at)->toBeNull()
        ->and(PF::groupsOfType($after, ['cash_out_fee']))->toBe([])
        ->and(DB::table('ledger_entries')->count())->toBe($ledger)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(0);

    foreach (['evt_late_paid', 'evt_late_failed'] as $eventId) {
        $closed = exhaustEvent($eventId);
        expect($closed->processed_at)->not->toBeNull()
            ->and($closed->error)->toBe(PaymentWebhookService::UNKNOWN_REF);
    }

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing);
    $problems = collect(app(SettlementService::class)->compare(PaymentProvider::Fake, SettlementService::day(now(config('app.display_timezone'))->format('Y-m-d')))['webhook_problems']);
    expect($problems->where('event_ref', 'rec_po_first')->pluck('error')->all())->toBe([PaymentWebhookService::UNKNOWN_REF, PaymentWebhookService::UNKNOWN_REF])
        ->and($problems->where('event_ref', 'rec_po_first')->pluck('event_type')->sort()->values()->all())->toBe(['payout.failed', 'payout.paid']);
    PF::assertLedgerClean();
});

it('reprocessing the retried attempt never reaches the old ref\'s events, and its own paid event completes it once', function () {
    [$user, $cashOut] = failedByEvent();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_second'));
    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'retry'));
    PF::event('payout.paid', ['ref' => 'rec_po_first', 'amount_centavos' => $cashOut->net_amount * 100], 'evt_late_paid')[0]->assertOk();
    expect($cashOut->fresh()->provider_ref)->toBe('rec_po_second');

    expect(payoutFlash(payoutAction($this->admin, $cashOut, 'reprocess-events')))->toBe('No events to reprocess.');

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toBe([])
        ->and(PaymentWebhook::query()->where('event_id', 'evt_late_paid')->sole()->error)->toBe(PaymentWebhookService::UNKNOWN_REF)
        ->and(AF::writes('payout_reprocess'))->toBe(0);

    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    $paid = $cashOut->fresh();
    expect($paid->status)->toBe(CashOutStatus::Paid)
        ->and($paid->provider_ref)->toBe('rec_po_second')
        ->and(PF::groupsOfType($paid, ['cash_out_fee']))->toHaveCount(1)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(1)
        ->and(PaymentWebhook::query()->where('event_id', 'evt_late_paid')->sole()->error)->toBe(PaymentWebhookService::UNKNOWN_REF);
    PF::assertLedgerClean();
});

it('still completes a failed payout from a late paid event before any retry, and then refuses the retry', function () {
    [$user, $cashOut] = failedByEvent();

    PF::event('payout.paid', ['ref' => 'rec_po_first', 'amount_centavos' => $cashOut->net_amount * 100], 'evt_late_paid')[0]->assertOk();

    $paid = $cashOut->fresh();
    expect($paid->status)->toBe(CashOutStatus::Paid)
        ->and($paid->provider_ref)->toBe('rec_po_first')
        ->and(PF::groupsOfType($paid, ['cash_out_fee']))->toHaveCount(1)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(1);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'retry'), 'CASH_OUT_NOT_RETRYABLE');

    expect(payoutState())->toBe($before);
    PF::assertLedgerClean();
});

// --- refund -----------------------------------------------------------------------------

it('refunds a failed payout: reversed, the points back, one reversal group, one notice, one payout_refund log', function () {
    [$user, $cashOut] = definitelyFailed();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));

    $after = $cashOut->fresh();
    $reversals = PF::groupsOfType($after, ['cash_out_reversal']);
    expect($after->status)->toBe(CashOutStatus::Reversed)
        ->and($after->reversed_at)->not->toBeNull()
        ->and($reversals)->toHaveCount(1)
        ->and(PF::groupsOfType($after, ['cash_out_fee']))->toBe([])
        ->and(PF::bucketsOf($reversals[0], $user))->toBe(['available' => 1000, 'pending_cash_out' => -1000])
        ->and(PF::balances($user))->toBe(['available' => 3000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(1);
    PF::assertBalanced($reversals[0]);
    AF::assertLogged($this->admin, 'payout_refund', $cashOut, ['status' => 'failed'], ['status' => 'reversed'], 1000);
    PF::assertLedgerClean();
});

it('refuses a staff refund of a payout that failed 29 minutes ago with CASH_OUT_NOT_REFUNDABLE_YET, writing nothing (fix round 1, J2)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now()->subMinutes(29), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
    $before = payoutState();

    $response = payoutAction($this->admin, $cashOut, 'refund');

    $response->assertRedirect();
    $flash = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['error'] ?? null;
    expect($flash['code'] ?? null)->toBe('CASH_OUT_NOT_REFUNDABLE_YET')
        ->and($flash['message'] ?? '')->not->toBe('')
        ->and($flash['errors'] ?? null)->toBe(['available_at' => $cashOut->failed_at->copy()->addMinutes(30)->toIso8601ZuluString()])
        ->and(payoutState())->toBe($before)
        ->and(AF::writes('payout_refund'))->toBe(0);
});

it('names when a just-failed payout can be refunded (fix round 1, J2)', function () {
    [$user, $account] = payoutUser();
    $failedAt = now()->subMinutes(29)->startOfSecond();
    $cashOut = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => $failedAt, 'failure_reason' => 'account_invalid', 'attempt' => 1]);

    try {
        app(PayoutAdminService::class)->refund($this->admin, $cashOut, PAYOUT_REASON);
        $this->fail('Expected CashOutNotRefundableYet');
    } catch (CashOutNotRefundableYet $e) {
        expect($e->status())->toBe(409)
            ->and($e->errors())->toBe(['available_at' => $failedAt->copy()->addMinutes(30)->toIso8601ZuluString()]);
    }
});

it('refunds a payout that failed 30 minutes ago (fix round 1, J2)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now()->subMinutes(30), 'failure_reason' => 'account_invalid', 'attempt' => 1]);

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed);
    AF::assertLogged($this->admin, 'payout_refund', $cashOut, ['status' => 'failed'], ['status' => 'reversed'], 1000);
    PF::assertLedgerClean();
});

/**
 * The refusal a staff action threw, for its errors.
 */
function payoutRefusal(callable $action): Throwable
{
    try {
        $action();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected the action to be refused');
}

it('waits on the latest failure: fail at T, retry at T+30, fail at T+31, retry at T+61, held, refund at T+62 (fix round 2, K1, K2)', function () {
    $service = app(PayoutAdminService::class);
    [$user, $account] = payoutUser();
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    Queue::fake();
    $this->gateway->willAnswer(RecordingGateway::failed('account_invalid'), RecordingGateway::failed('account_closed'));
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);

    $this->travel(30)->minutes();
    $service->retry($this->admin, $cashOut->fresh(), PAYOUT_REASON);
    $this->travel(1)->minutes();
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    $secondFailure = $cashOut->fresh()->failed_at;
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed)
        ->and($cashOut->fresh()->attempt)->toBe(2)
        ->and($secondFailure->toIso8601ZuluString())->toBe(now()->toIso8601ZuluString());

    $this->travel(29)->minutes();
    $available = ['available_at' => $secondFailure->copy()->addMinutes(30)->toIso8601ZuluString()];
    $retry = payoutRefusal(fn () => $service->retry($this->admin, $cashOut->fresh(), PAYOUT_REASON));
    $refund = payoutRefusal(fn () => $service->refund($this->admin, $cashOut->fresh(), PAYOUT_REASON));
    expect($retry)->toBeInstanceOf(CashOutNotRetryableYet::class)
        ->and($retry->errors())->toBe($available)
        ->and($refund)->toBeInstanceOf(CashOutNotRefundableYet::class)
        ->and($refund->errors())->toBe($available);

    $this->travel(1)->minutes();
    $user->forceFill(['dormant_review_required_at' => now()])->save();
    $service->retry($this->admin, $cashOut->fresh(), PAYOUT_REASON);
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    $held = $cashOut->fresh();
    expect($held->status)->toBe(CashOutStatus::Held)
        ->and($held->held_reason)->toBe(CashOutService::HELD_DORMANT_REVIEW)
        ->and($held->failed_at->toIso8601ZuluString())->toBe($secondFailure->toIso8601ZuluString())
        ->and($service->refundNotBefore($held))->toBeNull();

    $this->travel(1)->minutes();
    $service->refund($this->admin, $held, PAYOUT_REASON);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and($this->gateway->payouts)->toHaveCount(2);
    PF::assertLedgerClean();
});

it('refuses to refund a :dataset hold whose payout failed less than 30 minutes ago, writing nothing (fix round 2, K2)', function (string $reason) {
    [$user, $account] = payoutUser();
    $user->forceFill(['dormant_review_required_at' => $reason === CashOutService::HELD_DORMANT_REVIEW ? now()->subHour() : null])->save();
    $failedAt = now()->subMinutes(5)->startOfSecond();
    $held = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => $reason, 'failed_at' => $failedAt, 'attempt' => 1, 'retry_count' => 1]);
    $before = payoutState();

    $response = payoutAction($this->admin, $held, 'refund');

    $response->assertRedirect();
    $flash = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['error'] ?? null;
    expect($flash['code'] ?? null)->toBe('CASH_OUT_NOT_REFUNDABLE_YET')
        ->and($flash['errors'] ?? null)->toBe(['available_at' => $failedAt->copy()->addMinutes(30)->toIso8601ZuluString()])
        ->and(payoutState())->toBe($before)
        ->and(AF::writes('payout_refund'))->toBe(0)
        ->and(app(PayoutAdminService::class)->canRefund($held->fresh()))->toBeFalse();
})->with([CashOutService::HELD_DORMANT_REVIEW, CashOutService::HELD_FROZEN, CashOutService::HELD_PROVIDER_UNAVAILABLE]);

it('refuses a dormant refund as a whole when a requested sibling failed recently, naming the latest wait (fix round 2, K2)', function () {
    [$user, $first, $second] = dormantHolds();
    $account = PayoutAccount::query()->where('user_id', $user->id)->sole();
    PF::cashOutIn(CashOutStatus::Requested, $user, $account, 300, ['failed_at' => now()->subMinutes(20), 'attempt' => 1, 'retry_count' => 1]);
    $latestFailure = now()->subMinutes(5)->startOfSecond();
    PF::cashOutIn(CashOutStatus::Requested, $user, $account, 200, ['failed_at' => $latestFailure, 'attempt' => 1, 'retry_count' => 1]);
    $before = payoutState();

    $refusal = payoutRefusal(fn () => app(PayoutAdminService::class)->refund($this->admin, $first, PAYOUT_REASON));

    expect($refusal)->toBeInstanceOf(CashOutNotRefundableYet::class)
        ->and($refusal->errors())->toBe(['available_at' => $latestFailure->copy()->addMinutes(30)->toIso8601ZuluString()])
        ->and(payoutState())->toBe($before)
        ->and($user->fresh()->dormant_review_required_at)->not->toBeNull()
        ->and(AF::writes())->toBe(0);
});

it('refunds a dormant hold and its siblings once every failure is 30 minutes old (fix round 2, K2)', function () {
    [$user, $first, $second] = dormantHolds();
    $account = PayoutAccount::query()->where('user_id', $user->id)->sole();
    $first->forceFill(['failed_at' => now()->subMinutes(30), 'attempt' => 1, 'retry_count' => 1])->save();
    $requested = PF::cashOutIn(CashOutStatus::Requested, $user, $account, 300, ['failed_at' => now()->subMinutes(30), 'attempt' => 1, 'retry_count' => 1]);

    AF::assertFlashSuccess(payoutAction($this->admin, $first, 'refund'));

    expect([$first->fresh()->status, $second->fresh()->status, $requested->fresh()->status])->toBe([CashOutStatus::Reversed, CashOutStatus::Reversed, CashOutStatus::Reversed])
        ->and(PF::balances($user))->toBe(['available' => 3000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(AF::writes('payout_refund'))->toBe(3);
    PF::assertLedgerClean();
});

it('refunds a held cash-out (:dataset)', function (string $reason) {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => $reason]);

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and(PF::balances($user)['available'])->toBe(3000);
    AF::assertLogged($this->admin, 'payout_refund', $cashOut, ['status' => 'held'], ['status' => 'reversed'], 1000);
    PF::assertLedgerClean();
})->with(['frozen', 'suspended', 'provider_unavailable', 'fraud_review']);

it('refunds a held cash-out of a suspended user (Q16)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'suspended']);
    $user->forceFill(['status' => 'suspended', 'suspended_reason' => 'Reported for no-shows'])->save();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed);
    PF::assertLedgerClean();
});

it('refuses to refund a cash-out that is :dataset with INVALID_TRANSITION, writing nothing', function (CashOutStatus $status, array $attributes) {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn($status, $user, $account, 1000, $attributes);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'refund'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before);
})->with([
    'processing with an unknown outcome' => [CashOutStatus::Processing, ['outcome_unknown' => true, 'attempted_at' => now()->subHours(6)]],
    'processing, accepted' => [CashOutStatus::Processing, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_accepted_7']],
    'requested' => [CashOutStatus::Requested, []],
]);

it('refuses the same refund twice: one reversal, one notice, one log', function () {
    [$user, $cashOut] = definitelyFailed();
    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'refund'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before)
        ->and(PF::groupsOfType($cashOut, ['cash_out_reversal']))->toHaveCount(1)
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(1)
        ->and(AF::writes('payout_refund'))->toBe(1);
});

it('refuses to refund a paid cash-out: the shared settle key allows one settlement', function () {
    [, $cashOut] = definitelyFailed();
    app(CashOutService::class)->complete($cashOut, 'rec_po_late');
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'refund'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before)
        ->and(PF::groupsOfType($cashOut, ['cash_out_reversal']))->toBe([]);
    PF::assertLedgerClean();
});

it('rolls back a refund when it fails :dataset: status, ledger and log together', function (string $where) {
    [, $cashOut] = definitelyFailed();
    $before = payoutState();
    $where === 'after the log' ? AF::failAfterLog() : PF::failAfterSql('/^\s*insert\s+into\s+`?ledger_entries`?/');

    payoutAction($this->admin, $cashOut, 'refund')->assertStatus(500);

    expect(payoutState())->toBe($before)
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);
    PF::assertLedgerClean();
})->with(['after the log', 'after the ledger write']);

// --- release ----------------------------------------------------------------------------

it('releases a provider_unavailable hold to requested and queues it after commit, with one payout_release log', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable']);
    Queue::fake();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'release'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->fresh()->held_reason)->toBeNull();
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->id === $cashOut->id);
    AF::assertLogged($this->admin, 'payout_release', $cashOut, ['status' => 'held', 'held_reason' => 'provider_unavailable'], ['status' => 'requested']);
    PF::assertLedgerClean();
});

it('refuses to release a hold that has its own way out (:dataset)', function (string $reason) {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => $reason]);
    if ($reason === 'fraud_review') {
        PF::fastCashOutFlag($cashOut);
    }
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'release'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before);
})->with(['frozen', 'suspended', 'fraud_review']);

it('refuses to release a cash-out that is not held', function () {
    [, $cashOut] = definitelyFailed();
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'release'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before);
});

// --- dormant review (O6, O9, R2) --------------------------------------------------------

/**
 * A user marked for dormant review with two held dormant_review cash-outs.
 *
 * @return array{0: User, 1: CashOut, 2: CashOut}
 */
function dormantHolds(): array
{
    [$user, $account] = payoutUser(3000);
    $user->forceFill(['dormant_review_required_at' => now()->subHour()])->save();
    $first = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_DORMANT_REVIEW]);
    $second = PF::cashOutIn(CashOutStatus::Held, $user, $account, 500, ['held_reason' => CashOutService::HELD_DORMANT_REVIEW]);

    return [$user->fresh(), $first, $second];
}

it('releases every dormant_review hold of the user at once, clears the mark first and sends them', function () {
    [$user, $first, $second] = dormantHolds();
    [$other, $otherAccount] = payoutUser();
    $other->forceFill(['dormant_review_required_at' => now()->subHour()])->save();
    $untouched = PF::cashOutIn(CashOutStatus::Held, $other, $otherAccount, 1000, ['held_reason' => CashOutService::HELD_DORMANT_REVIEW]);

    AF::assertFlashSuccess(payoutAction($this->admin, $first, 'release'));

    expect($user->fresh()->dormant_review_required_at)->toBeNull()
        ->and($first->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($second->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and(collect($this->gateway->payouts)->pluck('cash_out_id')->sort()->values()->all())->toBe([$first->id, $second->id])
        ->and($untouched->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($other->fresh()->dormant_review_required_at)->not->toBeNull();
    $logs = payoutLogsOf('payout_release');
    expect(collect($logs)->pluck('subject_id')->sort()->values()->all())->toBe([$first->id, $second->id]);
    PF::assertLedgerClean();
});

it('refunds every dormant_review hold of the user at once and clears the mark', function () {
    [$user, $first, $second] = dormantHolds();

    AF::assertFlashSuccess(payoutAction($this->admin, $second, 'refund'));

    expect($user->fresh()->dormant_review_required_at)->toBeNull()
        ->and($first->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and($second->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and(PF::balances($user))->toBe(['available' => 3000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(collect(payoutLogsOf('payout_refund'))->map(fn ($log) => [$log->subject_id, $log->amount])->sortBy(0)->values()->all())->toBe([[$first->id, 1000], [$second->id, 500]])
        ->and($this->gateway->payouts)->toBe([]);
    foreach ([$first, $second] as $cashOut) {
        $groups = PF::groupsOfType($cashOut, ['cash_out_reversal']);
        expect($groups)->toHaveCount(1);
        PF::assertBalanced($groups[0]);
    }
    PF::assertLedgerClean();
});

it('refunds the user\'s requested, not yet claimed cash-out with the dormant holds (fix round 1, J4)', function () {
    [$user, $first, $second] = dormantHolds();
    $account = PayoutAccount::query()->where('user_id', $user->id)->sole();
    $requested = PF::cashOutIn(CashOutStatus::Requested, $user, $account, 300);
    [$other, $otherAccount] = payoutUser();
    $othersRequested = PF::cashOutIn(CashOutStatus::Requested, $other, $otherAccount, 300);

    AF::assertFlashSuccess(payoutAction($this->admin, $first, 'refund'));

    expect($requested->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and(PF::groupsOfType($requested, ['cash_out_reversal']))->toHaveCount(1)
        ->and($othersRequested->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and(PF::balances($user))->toBe(['available' => 3000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(collect(payoutLogsOf('payout_refund'))->map(fn ($log) => [$log->subject_id, $log->amount, $log->before['status']])->sortBy(0)->values()->all())
        ->toBe([[$first->id, 1000, 'held'], [$second->id, 500, 'held'], [$requested->id, 300, 'requested']])
        ->and($this->gateway->payouts)->toBe([]);

    app()->call([new ProcessCashOut($requested->fresh()), 'handle']);
    expect($this->gateway->payouts)->toBe([]);
    PF::assertLedgerClean();
});

it('sends the user\'s requested cash-out once with the released dormant holds (fix round 1, J4)', function () {
    [$user, $first, $second] = dormantHolds();
    $account = PayoutAccount::query()->where('user_id', $user->id)->sole();
    $requested = PF::cashOutIn(CashOutStatus::Requested, $user, $account, 300);

    AF::assertFlashSuccess(payoutAction($this->admin, $first, 'release'));

    expect($requested->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and(collect($this->gateway->payouts)->pluck('cash_out_id')->sort()->values()->all())->toBe([$first->id, $second->id, $requested->id])
        ->and(collect(payoutLogsOf('payout_release'))->pluck('subject_id')->sort()->values()->all())->toBe([$first->id, $second->id, $requested->id]);
    $log = collect(payoutLogsOf('payout_release'))->firstWhere('subject_id', $requested->id);
    expect($log->before)->toBe(['status' => 'requested'])
        ->and($log->after)->toBe(['status' => 'requested', 'dispatched' => true]);
    foreach ([$first, $second] as $held) {
        expect(collect(payoutLogsOf('payout_release'))->firstWhere('subject_id', $held->id)->after)->toBe(['status' => 'requested']);
    }

    app()->call([new ProcessCashOut($requested->fresh()), 'handle']);
    expect(collect($this->gateway->payouts)->where('cash_out_id', $requested->id))->toHaveCount(1);
    PF::assertLedgerClean();
});

it('rolls back a dormant release when it fails after a log write: holds and the mark stay', function () {
    [$user, $first] = dormantHolds();
    $before = payoutState();
    AF::failAfterLog();

    payoutAction($this->admin, $first, 'release')->assertStatus(500);

    expect(payoutState())->toBe($before)
        ->and($user->fresh()->dormant_review_required_at)->not->toBeNull()
        ->and($this->gateway->payouts)->toBe([]);
});

it('sends a cash-out requested after a dormant release, as the mark is gone', function () {
    [$user, $first] = dormantHolds();
    AF::assertFlashSuccess(payoutAction($this->admin, $first, 'release'));
    $account = PayoutAccount::query()->where('user_id', $user->id)->sole();
    $this->travel(1)->days();

    PF::cashOut($user->fresh(), 500, $account)->assertCreated();

    expect(CashOut::query()->where('user_id', $user->id)->latest('id')->first()->status)->not->toBe(CashOutStatus::Held);
});

// --- reprocess payout events (#49 b) ----------------------------------------------------

/**
 * A processing cash-out the provider accepted 4 hours ago (stuck branch c) whose
 * payout.paid arrived before its ref was stored and was closed by the sweeper.
 */
function stuckWithClosedEvent(): CashOut
{
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => false, 'attempted_at' => now()->subHours(4)]);
    PF::event('payout.paid', ['ref' => 'rec_po_stuck_c', 'amount_centavos' => $cashOut->net_amount * 100])[0]->assertOk();
    PaymentWebhook::query()->where('event_ref', 'rec_po_stuck_c')->update(['attempts' => 10, 'processed_at' => now()->subHours(3)]);
    $cashOut->forceFill(['provider_ref' => 'rec_po_stuck_c'])->save();

    expect(CashOut::stuckPayouts()->whereKey($cashOut->id)->exists())->toBeTrue();

    return $cashOut->fresh();
}

it('reprocesses the payout events of a stuck ref: the closed paid event completes the cash-out once', function () {
    $cashOut = stuckWithClosedEvent();

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'reprocess-events'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1)
        ->and(PaymentWebhook::query()->where('event_ref', 'rec_po_stuck_c')->sole()->error)->toBeNull();
    $log = AF::assertLogged($this->admin, 'payout_reprocess', $cashOut);
    expect($log->after)->toMatchArray(['events' => 1]);
    PF::assertLedgerClean();
});

it('refuses to reprocess events for a cash-out without a provider ref in processing', function () {
    [, $cashOut] = definitelyFailed();
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'reprocess-events'), 'INVALID_TRANSITION');

    expect(payoutState())->toBe($before);
});

// --- fix round 1, J10 ------------------------------------------------------------------

it('says the payout was queued after a retry (CR-L2)', function () {
    [, $cashOut] = definitelyFailed();
    Queue::fake();

    expect(payoutFlash(payoutAction($this->admin, $cashOut, 'retry')))->toBe('Payout queued.');
});

it('writes no log and says so when there are no events to reprocess (CR-L7)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => false, 'provider_ref' => 'rec_po_nothing', 'attempted_at' => now()->subHours(4)]);
    Queue::fake();
    $before = payoutState();

    expect(payoutFlash(payoutAction($this->admin, $cashOut, 'reprocess-events')))->toBe('No events to reprocess.');

    expect(payoutState())->toBe($before)
        ->and(AF::writes('payout_reprocess'))->toBe(0);
});

it('refuses to release a provider_unavailable hold of a frozen wallet with CASH_OUT_FROZEN, writing nothing (verifier low)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable']);
    WF::freezeCashOut($user);
    $before = payoutState();

    AF::assertFlashError(payoutAction($this->admin, $cashOut, 'release'), 'CASH_OUT_FROZEN');

    expect(payoutState())->toBe($before)
        ->and($this->gateway->payouts)->toBe([]);
});

it('marks the open fast cash-out flag actioned when its held payout is refunded (CR-L1)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);
    $flag = PF::fastCashOutFlag($cashOut);
    $otherFlag = PF::fastCashOutFlag(PF::cashOutIn(CashOutStatus::Held, $user, $account, 500, ['held_reason' => 'fraud_review']));

    AF::assertFlashSuccess(payoutAction($this->admin, $cashOut, 'refund'));

    $flag = $flag->fresh();
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and($flag->status->value)->toBe('actioned')
        ->and($flag->reviewed_by)->toBe($this->admin->id)
        ->and($flag->reviewed_at)->not->toBeNull()
        ->and($otherFlag->fresh()->status->value)->toBe('open');
    $log = AF::assertLogged($this->admin, 'payout_refund', $cashOut, ['status' => 'held', 'held_reason' => 'fraud_review'], ['status' => 'reversed', 'fraud_flag' => $flag->ulid], 1000);
    expect($log->reason)->toBe(PAYOUT_REASON);
});

it('rolls back the flag with the refund when the refund fails (CR-L1)', function () {
    [$user, $account] = payoutUser();
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);
    $flag = PF::fastCashOutFlag($cashOut);
    AF::failAfterLog();

    payoutAction($this->admin, $cashOut, 'refund')->assertStatus(500);

    expect($flag->fresh()->status->value)->toBe('open')
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Held);
});

it('queues the payouts an unfreeze releases or resumes only after it commits (CR-L3)', function () {
    [$user, $account] = payoutUser();
    $held = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'frozen']);
    $resend = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 500, ['outcome_unknown' => true, 'attempted_at' => now()->subHours(2)]);
    WF::freezeCashOut($user);
    Queue::fake();
    AF::failAfterLog();

    AF::post($this->admin, "/admin/users/{$user->ulid}/cash-out-unfreeze", ['reason' => 'Cleared after a call'], '/admin/fraud-flags')->assertStatus(500);

    Queue::assertNotPushed(ProcessCashOut::class);
    expect($held->fresh()->status)->toBe(CashOutStatus::Held)
        ->and(WF::wallet($user)->cash_out_frozen)->toBeTrue();
});

it('queues the released and resumed payouts once after an unfreeze commits (CR-L3)', function () {
    [$user, $account] = payoutUser();
    $held = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'frozen']);
    $resend = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 500, ['outcome_unknown' => true, 'attempted_at' => now()->subHours(2)]);
    WF::freezeCashOut($user);
    Queue::fake();

    AF::assertFlashSuccess(AF::post($this->admin, "/admin/users/{$user->ulid}/cash-out-unfreeze", ['reason' => 'Cleared after a call'], '/admin/fraud-flags'));

    Queue::assertPushed(ProcessCashOut::class, 2);
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->id === $held->id);
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->id === $resend->id);
});

it('queues the payouts a reinstatement releases only after it commits (CR-L3)', function () {
    [$user, $account] = payoutUser();
    $held = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'suspended']);
    $user->forceFill(['status' => 'suspended', 'suspended_reason' => 'Reported for no-shows'])->save();
    Queue::fake();
    AF::failAfterLog();

    AF::post($this->admin, "/admin/users/{$user->ulid}/reinstate", ['reason' => 'Appeal accepted'], "/admin/users/{$user->ulid}")->assertStatus(500);

    Queue::assertNotPushed(ProcessCashOut::class);
    expect($held->fresh()->status)->toBe(CashOutStatus::Held);
});

// --- who may act ------------------------------------------------------------------------

it('refuses a moderator every payout action with 403, writing nothing (:dataset)', function (string $action) {
    [, $cashOut] = definitelyFailed();
    $before = payoutState();

    AF::assertForbidden(payoutAction(AF::staff('moderator'), $cashOut, $action));

    expect(payoutState())->toBe($before);
})->with(['retry', 'refund', 'release', 'reprocess-events']);

it('lets the owner retry and refund (:dataset)', function (string $action) {
    [, $cashOut] = definitelyFailed();
    Queue::fake();

    AF::assertFlashSuccess(payoutAction(AF::staff('owner'), $cashOut, $action));

    expect(AF::writes($action === 'retry' ? 'payout_retry' : 'payout_refund'))->toBe(1);
})->with(['retry', 'refund']);

it('refuses staff acting on their own linked account with ADMIN_SELF_ACTION (:dataset)', function (string $action) {
    [$user, $account] = payoutUser();
    $cashOut = $action === 'release'
        ? PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'provider_unavailable'])
        : definitelyFailedFor($user, $account);
    $linked = AF::staff('admin', linked: $user);
    $before = payoutState();

    AF::assertSelfRefused(payoutAction($linked, $cashOut, $action));

    expect(payoutState())->toBe($before);
})->with(['retry', 'refund', 'release']);

function definitelyFailedFor(User $user, PayoutAccount $account): CashOut
{
    return PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failed_at' => now(), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
}

it('sends a write without a recent password confirmation to the confirm page, writing nothing (:dataset)', function (string $action) {
    [, $cashOut] = definitelyFailed();
    session()->forget('auth.password_confirmed_at');
    $before = payoutState();

    payoutAction($this->admin, $cashOut, $action)->assertRedirect('/admin/user/confirm-password');

    expect(payoutState())->toBe($before);
})->with(['retry', 'refund', 'release']);

it('needs a reason for every payout action (:dataset)', function (string $action) {
    [, $cashOut] = definitelyFailed();
    $before = payoutState();

    payoutAction($this->admin, $cashOut, $action, [])->assertSessionHasErrors('reason');

    expect(payoutState())->toBe($before);
})->with(['retry', 'refund', 'release', 'reprocess-events']);

it('answers 404 for an unknown cash-out', function () {
    AF::post($this->admin, '/admin/cash-outs/01JAAAAAAAAAAAAAAAAAAAAAAA/refund', ['reason' => PAYOUT_REASON])->assertNotFound();
});
