<?php

use App\Enums\CashOutStatus;
use App\Enums\TaskStatus;
use App\Jobs\DetectFraud;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\FraudFlag;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13, owner decision Q7 (decision 0009), D2: the fast cash-in →
| cash-out rule, checked when the cash-out is requested.
|
| Contract assumed:
|   FraudService::checkFastCashOut(User, CashOut): ?FraudFlag, called inside
|   CashOutService::request after the debit (same transaction): the user has a
|   cash-in paid within fraud.fast_cash_out_hours (24) before the request and
|   completed no task as worker (tasks.worker_id, status completed,
|   completed_at) since that cash-in →
|     one open fraud_flags row: kind fast_cash_out, user_id = the user,
|       other_user_id null, details {cash_out_ulid, cash_in_ulids, hours, points},
|       dedupe_key "fast_cash_out:{cash_out id}";
|     the cash-out held with held_reason fraud_review
|       (CashOutService::HELD_FRAUD_REVIEW); the job never sends it.
|   The user's API shows it as processing; nothing says review or fraud.
|   FraudService::clear on a fast_cash_out flag releases its cash-out (held →
|   requested, queued after commit; lock order: cash-out, then flag).
|   A freeze taken from the flag keeps the cash-out held; staff may refund it.
|   DetectFraud also flags cash-outs the request-time check missed (a window
|   the owner widened later): detection only, the cash-out is left as it is.
|   The fraud page shows a fast_cash_out flag's cash-in times, the cash-out
|   amount and its masked account: flags[].cash_out {ulid, points, status,
|   account_number_masked}, flags[].cash_ins [{ulid, points, paid_at}].
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store', 'wallet.cash-outs.show');
    AF::confirmPassword();
    $this->gateway = RecordingGateway::install();
});

/**
 * A tier 2 user with an account past its cooldown, an established balance of
 * 500, and a fresh cash-in of $points paid $hoursAgo hours ago.
 *
 * @return array{0: User, 1: PayoutAccount, 2: CashIn}
 */
function fastUser(int|float $hoursAgo, int $points = 1000): array
{
    [$user, $account] = PF::tierTwoWithAccount(500);
    $cashIn = PF::fundHoursAgo($user, $points, $hoursAgo);

    return [$user->fresh(), $account, $cashIn];
}

function fastFlags(): array
{
    return FraudFlag::query()->where('kind', 'fast_cash_out')->orderBy('id')->get()->all();
}

function onlyCashOut(User $user): CashOut
{
    return CashOut::query()->where('user_id', $user->id)->sole();
}

/**
 * A task of $points completed by $worker $hoursAgo hours ago and released to
 * them through WalletService (net $points minus the task fee).
 */
function workerCompletedAt(User $worker, int|float $hoursAgo, int $points = 1100): void
{
    $now = now()->toImmutable();
    test()->travelTo($now->subMinutes((int) round($hoursAgo * 60)));
    $poster = T::poster(0);
    WF::fund($poster, $points);
    $task = T::task($poster, [
        'status' => TaskStatus::Completed, 'worker_id' => $worker->id, 'applications_open' => false,
        'points' => $points, 'fee' => max(intdiv($points * 5, 100), 10),
        'completed_at' => now(), 'completed_by' => 'poster',
    ]);
    WF::service()->lockForTask($task);
    WF::service()->releaseToWorker($task);
    test()->travelTo($now);
}

// --- the rule at the request ------------------------------------------------------------

it('holds a cash-out requested 23 hours after a paid cash-in and opens one fast_cash_out flag', function () {
    [$user, $account, $cashIn] = fastUser(23);

    PF::cashOut($user, 1000, $account)->assertCreated()->assertJsonPath('data.status', 'processing');

    $cashOut = onlyCashOut($user);
    $flags = fastFlags();
    expect($cashOut->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->held_reason)->toBe('fraud_review')
        ->and($this->gateway->payouts)->toBe([])
        ->and($flags)->toHaveCount(1)
        ->and($flags[0]->status->value)->toBe('open')
        ->and($flags[0]->user_id)->toBe($user->id)
        ->and($flags[0]->other_user_id)->toBeNull()
        ->and($flags[0]->dedupe_key)->toBe("fast_cash_out:{$cashOut->id}")
        ->and($flags[0]->details)->toHaveKeys(['cash_out_ulid', 'cash_in_ulids', 'hours', 'points'])
        ->and($flags[0]->details['cash_out_ulid'])->toBe($cashOut->ulid)
        ->and($flags[0]->details['cash_in_ulids'])->toBe([$cashIn->ulid])
        ->and($flags[0]->details['points'])->toBe(1000)
        ->and(PF::balances($user))->toBe(['available' => 500, 'locked' => 0, 'pending_cash_out' => 1000]);
    PF::assertLedgerClean();
});

it('records that the flag came from the request (fix round 1, J6)', function () {
    [$user, $account] = fastUser(2);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(fastFlags()[0]->details['source'])->toBe('request');
});

it('does not hold a cash-out requested 25 hours after the cash-in', function () {
    [$user, $account] = fastUser(25);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->not->toBe(CashOutStatus::Held)
        ->and($this->gateway->payouts)->toHaveCount(1)
        ->and(fastFlags())->toBe([]);
});

it('does not hold the cash-out of a user who completed a task as worker since the cash-in', function () {
    [$user, $account] = fastUser(10);
    workerCompletedAt($user, 3);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->not->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toBe([]);
});

it('still holds it when the only task completed as worker came before the cash-in', function () {
    [$user, $account] = fastUser(10);
    workerCompletedAt($user, 12);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toHaveCount(1);
});

it('holds the cash-out when the worker earnings since the cash-in are less than its points (owner D2, fix round 1, J8)', function () {
    [$user, $account] = fastUser(10);
    workerCompletedAt($user, 3, 110);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toHaveCount(1);
});

it('does not hold the cash-out when the worker earnings since the cash-in cover its points (owner D2, fix round 1, J8)', function () {
    [$user, $account] = fastUser(10);
    workerCompletedAt($user, 3, 1053);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->not->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toBe([]);
});

it('holds the cash-out when the earnings came before the newest cash-in of the window (owner D2, fix round 1, J8)', function () {
    [$user, $account] = fastUser(10);
    workerCompletedAt($user, 5, 1053);
    PF::fundHoursAgo($user, 200, 2);

    PF::cashOut($user->fresh(), 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toHaveCount(1);
});

it('applies the same earnings rule in the daily sweep (owner D2, fix round 1, J8)', function () {
    W::setSetting('fraud', 'fast_cash_out_hours', 4);
    [$covered, $coveredAccount] = fastUser(10);
    workerCompletedAt($covered, 6, 1053);
    [$short, $shortAccount] = fastUser(10);
    workerCompletedAt($short, 6, 110);
    PF::cashOut($covered, 1000, $coveredAccount)->assertCreated();
    PF::cashOut($short, 1000, $shortAccount)->assertCreated();
    expect(fastFlags())->toBe([]);
    W::setSetting('fraud', 'fast_cash_out_hours', 24);

    app()->call([new DetectFraud, 'handle']);

    expect(array_map(fn (FraudFlag $flag) => $flag->user_id, fastFlags()))->toBe([$short->id]);
});

it('reads the window from fraud.fast_cash_out_hours', function () {
    W::setSetting('fraud', 'fast_cash_out_hours', 48);
    [$user, $account] = fastUser(30);

    PF::cashOut($user, 1000, $account)->assertCreated();

    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held);
});

it('shows the held cash-out as processing on the user\'s API, never as held or under review', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held);

    $shown = PF::showCashOut($user, onlyCashOut($user))->assertOk();

    expect($shown->json('data.status'))->toBe('processing')
        ->and(strtolower((string) $shown->getContent()))->not->toContain('review')->not->toContain('fraud')->not->toContain('held');
});

it('answers a replay with the same cash-out and keeps one flag', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account, 'fast-replay-1')->assertCreated();

    PF::cashOut($user, 1000, $account, 'fast-replay-1')->assertOk();

    expect(CashOut::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(fastFlags())->toHaveCount(1)
        ->and($this->gateway->payouts)->toBe([]);
});

it('rolls back the cash-out and its debit when the request fails after the flag insert', function () {
    [$user, $account] = fastUser(2);
    $before = AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags');
    PF::failAfterSql('/^\s*insert\s+into\s+`?fraud_flags`?/');

    PF::cashOut($user, 1000, $account)->assertStatus(500);

    expect(AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags'))->toBe($before)
        ->and(fastFlags())->toBe([])
        ->and(PF::balances($user)['available'])->toBe(1500);
    PF::assertLedgerClean();
});

// --- staff review -----------------------------------------------------------------------

it('releases and pays the held cash-out when staff clear the flag', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $flag = fastFlags()[0];
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_fast_cleared'));
    $admin = AF::staff('admin');

    AF::assertFlashSuccess(AF::post($admin, "/admin/fraud-flags/{$flag->ulid}/clear", ['reason' => 'Cashed in for a cancelled task'], '/admin/fraud-flags'));

    $cashOut = onlyCashOut($user);
    expect($flag->fresh()->status->value)->toBe('cleared')
        ->and($cashOut->status)->toBe(CashOutStatus::Paid)
        ->and($cashOut->held_reason)->toBeNull()
        ->and($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0"])
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1)
        ->and(AF::writes('fraud_clear'))->toBe(1);
    PF::assertLedgerClean();
});

it('commits a clear whose payout could not be queued, leaving the cash-out requested for the sweeper (fix round 2, N1)', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $flag = fastFlags()[0];
    $admin = AF::staff('admin');
    Exceptions::fake();
    config(['queue.connections.broken' => ['driver' => 'missing-driver'], 'queue.default' => 'broken']);

    AF::assertFlashSuccess(AF::post($admin, "/admin/fraud-flags/{$flag->ulid}/clear", ['reason' => 'Cashed in for a cancelled task'], '/admin/fraud-flags'));

    expect($flag->fresh()->status->value)->toBe('cleared')
        ->and(onlyCashOut($user)->status)->toBe(CashOutStatus::Requested)
        ->and($this->gateway->payouts)->toBe([])
        ->and(AF::writes('fraud_clear'))->toBe(1);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('keeps the cash-out held when staff freeze from the flag, and refunds it on request', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $flag = fastFlags()[0];
    $admin = AF::staff('admin');

    AF::assertFlashSuccess(AF::post($admin, "/admin/users/{$user->ulid}/cash-out-freeze", ['reason' => 'Card used by someone else', 'fraud_flag' => $flag->ulid], '/admin/fraud-flags'));

    $cashOut = onlyCashOut($user);
    expect($flag->fresh()->status->value)->toBe('actioned')
        ->and($cashOut->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->held_reason)->toBe('fraud_review')
        ->and($this->gateway->payouts)->toBe([]);

    AF::assertFlashSuccess(AF::post($admin, "/admin/cash-outs/{$cashOut->ulid}/refund", ['reason' => 'Refund after the review'], '/admin/cash-outs?status=failed'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and(PF::balances($user))->toBe(['available' => 1500, 'locked' => 0, 'pending_cash_out' => 0])
        ->and($this->gateway->payouts)->toBe([]);
    PF::assertLedgerClean();
});

it('lets staff release a fraud_review hold after a freeze from the flag, once the wallet is unfrozen (owner N1, fix round 1, J7)', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $flag = fastFlags()[0];
    $admin = AF::staff('admin');
    $cashOut = onlyCashOut($user);
    AF::assertFlashSuccess(AF::post($admin, "/admin/users/{$user->ulid}/cash-out-freeze", ['reason' => 'Card used by someone else', 'fraud_flag' => $flag->ulid], '/admin/fraud-flags'));
    $before = AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags');

    AF::assertFlashError(AF::post($admin, "/admin/cash-outs/{$cashOut->ulid}/release", ['reason' => 'Checked with the user'], '/admin/cash-outs?status=failed'), 'CASH_OUT_FROZEN');

    expect(AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags'))->toBe($before)
        ->and(AF::writes('payout_release'))->toBe(0);
    $row = collect(AF::listOf(AF::props(AF::get($admin, '/admin/cash-outs')), 'cash_outs'))->firstWhere('ulid', $cashOut->ulid);
    expect($row['can_release'])->toBeFalse();

    AF::assertFlashSuccess(AF::post($admin, "/admin/users/{$user->ulid}/cash-out-unfreeze", ['reason' => 'Owner confirmed the card'], '/admin/fraud-flags'));
    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held);
    $row = collect(AF::listOf(AF::props(AF::get($admin, '/admin/cash-outs')), 'cash_outs'))->firstWhere('ulid', $cashOut->ulid);
    expect($row['can_release'])->toBeTrue();
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_fast_released'));

    AF::assertFlashSuccess(AF::post($admin, "/admin/cash-outs/{$cashOut->ulid}/release", ['reason' => 'Checked with the user'], '/admin/cash-outs?status=failed'));

    $paid = onlyCashOut($user);
    expect($paid->status)->toBe(CashOutStatus::Paid)
        ->and($paid->held_reason)->toBeNull()
        ->and($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0"])
        ->and(PF::groupsOfType($paid, ['cash_out_fee']))->toHaveCount(1)
        ->and($flag->fresh()->status->value)->toBe('actioned');
    $log = AF::logs('payout_release')->sole();
    expect($log->subject_id)->toBe($cashOut->id)
        ->and($log->admin_user_id)->toBe($admin->id)
        ->and($log->before)->toBe(['status' => 'held', 'held_reason' => 'fraud_review'])
        ->and($log->after)->toBe(['status' => 'requested']);
    PF::assertLedgerClean();
});

it('refuses to release a fraud_review hold while its flag is open: clear the flag instead (fix round 1, J7)', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $admin = AF::staff('admin');
    $cashOut = onlyCashOut($user);
    $before = AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags');

    AF::assertFlashError(AF::post($admin, "/admin/cash-outs/{$cashOut->ulid}/release", ['reason' => 'Checked with the user'], '/admin/cash-outs?status=failed'), 'INVALID_TRANSITION');

    expect(AF::stateWith('cash_outs', 'ledger_entries', 'fraud_flags'))->toBe($before)
        ->and($this->gateway->payouts)->toBe([])
        ->and(collect(AF::listOf(AF::props(AF::get($admin, '/admin/cash-outs')), 'cash_outs'))->firstWhere('ulid', $cashOut->ulid)['can_release'])->toBeFalse();
});

it('refuses staff linked to the user to clear the flag, releasing nothing', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $flag = fastFlags()[0];
    $linked = AF::staff('admin', linked: $user);

    AF::assertSelfRefused(AF::post($linked, "/admin/fraud-flags/{$flag->ulid}/clear", ['reason' => 'Looks fine'], '/admin/fraud-flags'));

    expect(onlyCashOut($user)->status)->toBe(CashOutStatus::Held)
        ->and($flag->fresh()->status->value)->toBe('open')
        ->and($this->gateway->payouts)->toBe([]);
});

it('shows the cash-in times, the cash-out amount and the masked account on the fraud page', function () {
    [$user, $account, $cashIn] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $cashOut = onlyCashOut($user);

    $response = AF::get(AF::staff('admin'), '/admin/fraud-flags');
    $flag = collect(AF::listOf(AF::props($response), 'flags'))->firstWhere('kind', 'fast_cash_out');

    expect($flag['cash_out'])->toMatchArray(['ulid' => $cashOut->ulid, 'points' => 1000, 'account_number_masked' => PF::mask(PF::NUMBER)])
        ->and($flag['cash_ins'])->toHaveCount(1)
        ->and($flag['cash_ins'][0])->toMatchArray(['ulid' => $cashIn->ulid, 'points' => 1000, 'paid_at' => $cashIn->paid_at->utc()->toIso8601ZuluString()])
        ->and(array_column($flag['users'], 'ulid'))->toBe([$user->ulid]);
    expect(AF::propsJson($response))->not->toContain(PF::NUMBER)->not->toContain((string) $user->legal_name);
});

// --- the daily sweep --------------------------------------------------------------------

it('flags a cash-out the request missed after the owner widened the window, leaving the cash-out as it is', function () {
    W::setSetting('fraud', 'fast_cash_out_hours', 12);
    [$user, $account] = fastUser(20);
    PF::cashOut($user, 1000, $account)->assertCreated();
    $cashOut = onlyCashOut($user);
    $status = $cashOut->status;
    expect($status)->not->toBe(CashOutStatus::Held)
        ->and(fastFlags())->toBe([]);
    W::setSetting('fraud', 'fast_cash_out_hours', 24);

    app()->call([new DetectFraud, 'handle']);

    $flags = fastFlags();
    expect($flags)->toHaveCount(1)
        ->and($flags[0]->dedupe_key)->toBe("fast_cash_out:{$cashOut->id}")
        ->and($flags[0]->details['cash_out_ulid'])->toBe($cashOut->ulid)
        ->and($cashOut->fresh()->status)->toBe($status)
        ->and(AF::writes())->toBe(0);
});

it('records a swept flag\'s source and tells staff its payout was not held (fix round 1, J6)', function () {
    W::setSetting('fraud', 'fast_cash_out_hours', 12);
    [$user, $account] = fastUser(20);
    PF::cashOut($user, 1000, $account)->assertCreated();
    W::setSetting('fraud', 'fast_cash_out_hours', 24);
    app()->call([new DetectFraud, 'handle']);
    [$heldUser, $heldAccount] = fastUser(2);
    PF::cashOut($heldUser, 1000, $heldAccount)->assertCreated();

    $flags = collect(AF::listOf(AF::props(AF::get(AF::staff('admin'), '/admin/fraud-flags')), 'flags'))->where('kind', 'fast_cash_out')->keyBy(fn (array $flag) => $flag['users'][0]['ulid']);

    expect(fastFlags()[0]->details['source'])->toBe('sweep')
        ->and($flags[$user->ulid]['source'])->toBe('sweep')
        ->and($flags[$user->ulid]['cash_out']['status'])->not->toBe('held')
        ->and($flags[$heldUser->ulid]['source'])->toBe('request')
        ->and($flags[$heldUser->ulid]['cash_out']['status'])->toBe('held');
    expect((string) file_get_contents(resource_path('js/Pages/Admin/FraudFlags/Index.vue')))
        ->toContain('Detected after the request — payout not held')
        ->not->toContain('the payout waits for this review');
});

it('never tells staff that clearing sends a payout held for another reason (fix round 2, K4)', function (string $reason) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => $reason]);
    PF::fastCashOutFlag($cashOut);
    [$reviewUser, $reviewAccount] = PF::tierTwoWithAccount(2000);
    PF::fastCashOutFlag(PF::cashOutIn(CashOutStatus::Held, $reviewUser, $reviewAccount, 1000, ['held_reason' => 'fraud_review']));

    $flags = collect(AF::listOf(AF::props(AF::get(AF::staff('admin'), '/admin/fraud-flags')), 'flags'))->where('kind', 'fast_cash_out')->keyBy(fn (array $flag) => $flag['users'][0]['ulid']);

    expect($flags[$user->ulid]['cash_out']['status'])->toBe('held')
        ->and($flags[$user->ulid]['cash_out']['held_reason'])->toBe($reason)
        ->and($flags[$reviewUser->ulid]['cash_out']['held_reason'])->toBe('fraud_review');
    $page = (string) file_get_contents(resource_path('js/Pages/Admin/FraudFlags/Index.vue'));
    expect($page)
        ->toContain('<p v-if="flag.cash_out?.held_reason === \'fraud_review\'" class="mt-2 text-xs text-muted">Clearing the flag sends this held cash-out.')
        ->toContain('<p v-else-if="flag.cash_out?.status === \'held\'" class="mt-2 text-xs text-muted">This payout is held for {{ heldLabel[flag.cash_out.held_reason] ?? flag.cash_out.held_reason }}, not for this review — clearing the flag does not send it.</p>')
        ->toContain("{$reason}: '")
        ->not->toContain("flag.cash_out.status !== 'held'");
})->with(['frozen', 'dormant_review']);

it('adds no second flag for the same cash-out on a rerun', function () {
    [$user, $account] = fastUser(2);
    PF::cashOut($user, 1000, $account)->assertCreated();

    app()->call([new DetectFraud, 'handle']);
    app()->call([new DetectFraud, 'handle']);

    expect(fastFlags())->toHaveCount(1);
});

it('does not flag a cash-out with no fast cash-in in the sweep', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOut($user, 1000, $account)->assertCreated();

    app()->call([new DetectFraud, 'handle']);

    expect(fastFlags())->toBe([])
        ->and(DB::table('fraud_flags')->count())->toBe(0);
});
