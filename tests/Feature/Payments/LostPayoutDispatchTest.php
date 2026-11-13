<?php

use App\Enums\CashOutStatus;
use App\Jobs\DispatchRequestedCashOuts;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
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
