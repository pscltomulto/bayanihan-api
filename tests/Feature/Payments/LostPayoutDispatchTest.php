<?php

use App\Enums\CashOutStatus;
use App\Exceptions\PayoutStuck;
use App\Jobs\DispatchRequestedCashOuts;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (9a) E2: a cash-out whose payout job was never queued (the
| dispatch failed after the commit, or the process died between them) is not
| stranded in requested. The request still answers 201; a replay of the same
| request queues the payout again, and DispatchRequestedCashOuts (every five
| minutes) queues every cash-out still requested after MIN_AGE_MINUTES. The
| job is unique per cash-out, so a payout already queued is not queued twice.
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store');
    $this->gateway = RecordingGateway::install();
});

function breakQueue(): void
{
    config(['queue.connections.broken' => ['driver' => 'missing-driver'], 'queue.default' => 'broken']);
}

function dispatchRequestedCashOuts(): void
{
    app()->call([new DispatchRequestedCashOuts, 'handle']);
}

it('answers 201 and keeps the debited cash-out requested when queuing its payout fails', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    breakQueue();

    $ulid = PF::cashOut($user, 1000, $account, 'lost-dispatch-1')->assertCreated()->json('data.ulid');

    expect(CashOut::query()->where('ulid', $ulid)->sole()->status)->toBe(CashOutStatus::Requested)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
});

it('queues the payout again when the request is replayed while the cash-out is still requested', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    breakQueue();
    PF::cashOut($user, 1000, $account, 'lost-dispatch-2')->assertCreated();
    config(['queue.default' => 'sync']);
    Queue::fake([ProcessCashOut::class]);

    PF::cashOut($user, 1000, $account, 'lost-dispatch-2')->assertOk();

    Queue::assertPushed(ProcessCashOut::class, 1);
});

it('does not queue the payout again on a replay once it was claimed', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['request_key' => 'lost-dispatch-3']);
    Queue::fake([ProcessCashOut::class]);

    PF::cashOut($user, 1000, $account, 'lost-dispatch-3')->assertOk();

    Queue::assertNotPushed(ProcessCashOut::class);
});

it('queues a cash-out still requested after :dataset minutes, and pays it once', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->gateway->willAnswer(RecordingGateway::paid());

    $this->travel(DispatchRequestedCashOuts::MIN_AGE_MINUTES + 1)->minutes();
    dispatchRequestedCashOuts();
    dispatchRequestedCashOuts();

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid)
        ->and($this->gateway->payouts)->toHaveCount(1);
    PF::assertLedgerClean();
})->with([DispatchRequestedCashOuts::MIN_AGE_MINUTES]);

it('leaves a cash-out younger than MIN_AGE_MINUTES to its own job, and any other status alone', function () {
    Queue::fake([ProcessCashOut::class]);
    [$user, $account] = PF::tierTwoWithAccount(5000);
    PF::requestedCashOut($user, $account, 1000);
    foreach ([CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed] as $status) {
        PF::cashOutIn($status, $user, $account, 1000, ['created_at' => now()->subHour()]);
    }

    dispatchRequestedCashOuts();

    Queue::assertNotPushed(ProcessCashOut::class);
});

it('schedules DispatchRequestedCashOuts every five minutes, without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === DispatchRequestedCashOuts::class);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('holds a cash-out whose provider cannot be used as provider_unavailable, reports it once, and stops queuing it', function () {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000, attributes: ['provider' => 'paymongo']);

    app()->call([new ProcessCashOut($cashOut), 'handle']);

    $row = $cashOut->fresh();
    expect($row->status)->toBe(CashOutStatus::Held)
        ->and($row->held_reason)->toBe('provider_unavailable')
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000)
        ->and($this->gateway->payouts)->toBe([]);
    Exceptions::assertReported(fn (PayoutStuck $e) => str_contains($e->getMessage(), $cashOut->ulid) && str_contains($e->getMessage(), 'provider_unavailable'));

    Queue::fake([ProcessCashOut::class]);
    $this->travel(DispatchRequestedCashOuts::MIN_AGE_MINUTES + 1)->minutes();
    dispatchRequestedCashOuts();
    Queue::assertNotPushed(ProcessCashOut::class);
    PF::assertLedgerClean();
});

it('leaves a resend whose provider cannot be used processing with an unknown outcome, never held', function () {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider' => 'paymongo', 'outcome_unknown' => true, 'attempted_at' => now()->subHour()]);

    app()->call([new ProcessCashOut($cashOut), 'handle']);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->fresh()->outcome_unknown)->toBeTrue();
    Exceptions::assertReported(PayoutStuck::class);
});

it('reaches every requested cash-out over successive runs, even with more than one batch waiting', function () {
    Queue::fake([ProcessCashOut::class]);
    [$user, $account] = PF::tierTwoWithAccount();
    $ids = CashOut::factory()->count(DispatchRequestedCashOuts::BATCH + 1)->create([
        'user_id' => $user->id, 'payout_account_id' => $account->id, 'account_number' => $account->account_number,
        'account_name' => $account->account_name, 'created_at' => now()->subHour(),
    ])->pluck('id')->sort()->values()->all();

    dispatchRequestedCashOuts();
    dispatchRequestedCashOuts();

    $pushed = Queue::pushed(ProcessCashOut::class)->map(fn (ProcessCashOut $job) => $job->cashOut->id)->unique()->sort()->values()->all();
    expect($pushed)->toBe($ids);
});
