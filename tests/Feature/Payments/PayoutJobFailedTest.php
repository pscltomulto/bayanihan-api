<?php

use App\Enums\CashOutStatus;
use App\Exceptions\PayoutStuck;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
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
