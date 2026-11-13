<?php

use App\Enums\CashOutStatus;
use App\Exceptions\PayoutStuck;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Services\CashOutService;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 1 (9a) E8: when ProcessCashOut gives up (its tries ran out or it
| failed for good), failed() reports a PayoutStuck naming the cash-out, and
| the cash-out stays where 9b's console will list it: processing with an
| unknown outcome (CashOut::stuckPayouts()), or requested for
| DispatchRequestedCashOuts. It is never refunded.
*/

beforeEach(function () {
    PF::boot();
    $this->gateway = RecordingGateway::install();
});

it('reports a stuck payout and leaves the cash-out processing with an unknown outcome, listed for staff', function () {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $error = new RuntimeException('cURL error 28: Operation timed out');
    $this->gateway->willAnswer($error);
    $job = new ProcessCashOut($cashOut->fresh());

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    $job->failed($error);

    Exceptions::assertReported(fn (PayoutStuck $e) => str_contains($e->getMessage(), $cashOut->ulid) && $e->getPrevious() === $error);
    $row = $cashOut->fresh();
    expect($row->status)->toBe(CashOutStatus::Processing)
        ->and($row->outcome_unknown)->toBeTrue()
        ->and(PF::groupsOfType($cashOut, ['cash_out_reversal']))->toBe([]);

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    expect(CashOut::stuckPayouts()->pluck('id')->all())->toBe([$cashOut->id]);
});

it('does not list a payout still in flight or one the provider accepted', function () {
    [$user, $account] = PF::tierTwoWithAccount(5000);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()]);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_accepted_stuck', 'attempted_at' => now()->subHour()]);

    expect(CashOut::stuckPayouts()->count())->toBe(0);
});

it('marks the cash-out the job gave up on, and a new claim clears the mark', function () {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->gateway->willAnswer(RecordingGateway::unknown());
    $job = new ProcessCashOut($cashOut->fresh());

    app()->call([$job, 'handle']);
    expect($cashOut->fresh()->gave_up_at)->toBeNull();
    $job->failed(null);
    expect($cashOut->fresh()->gave_up_at)->not->toBeNull();

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    expect(app(CashOutService::class)->claim($cashOut->fresh()))->not->toBeNull()
        ->and($cashOut->fresh()->gave_up_at)->toBeNull();
});

it('does not mark a cash-out the job gave up on before claiming it', function () {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);

    (new ProcessCashOut($cashOut))->failed(new RuntimeException('worker lost'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->fresh()->gave_up_at)->toBeNull();
});

it('lists stuck payouts: given up, left with no job for STUCK_AFTER_HOURS, or accepted with no event for STUCK_AFTER_HOURS', function () {
    [$user, $account] = PF::tierTwoWithAccount(20000);
    $old = now()->subHours(CashOut::STUCK_AFTER_HOURS)->subMinute();
    $recent = now()->subHours(CashOut::STUCK_AFTER_HOURS)->addMinutes(5);
    $givenUp = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(2), 'gave_up_at' => now()]);
    $noJob = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => $old]);
    $accepted = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_no_event', 'attempted_at' => $old->copy()->addSecond()]);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subMinutes(20)]);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider_ref' => 'rec_po_event_due', 'attempted_at' => $recent]);
    PF::cashOutIn(CashOutStatus::Paid, $user, $account, 1000, ['provider_ref' => 'rec_po_paid', 'attempted_at' => $old, 'gave_up_at' => $old]);

    expect(CashOut::stuckPayouts()->pluck('id')->all())->toBe([$noJob->id, $accepted->id, $givenUp->id]);
});

it('words the stuck payout report by the cash-out\'s status', function (CashOutStatus $status, array $attributes, string $expected) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000, $attributes);

    expect((new PayoutStuck($cashOut))->getMessage())->toContain($cashOut->ulid)->toContain($expected);
})->with([
    'processing' => [CashOutStatus::Processing, ['outcome_unknown' => true], 'unknown outcome'],
    'requested' => [CashOutStatus::Requested, [], 'queues it again'],
    'held' => [CashOutStatus::Held, ['held_reason' => 'provider_unavailable'], 'held (provider_unavailable)'],
]);
