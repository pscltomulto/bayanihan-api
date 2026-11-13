<?php

use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Payments\PaymentGateway;
use App\Services\CashOutService;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 1 (9a) E3: claiming a cash-out marks its outcome unknown in the
| same update that moves it to processing, and only a result clears it. A
| worker that dies (or a job that fails) between the claim and recording the
| result therefore leaves a cash-out the next delivery resends with the same
| provider key. A claim younger than the job's timeout is still in flight
| and is never resent. The job's timeout is above the gateway's HTTP timeout
| and below every queue connection's retry_after.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    $this->gateway = RecordingGateway::install();
});

function redeliveryCase(): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(2000);

    return PF::requestedCashOut($user, $account, 1000);
}

function deliverPayout(CashOut $cashOut): void
{
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
}

it('marks the outcome unknown in the claim itself', function () {
    $this->freezeSecond();
    $cashOut = app(CashOutService::class)->claim(redeliveryCase());

    $row = $cashOut->fresh();
    expect($row->status)->toBe(CashOutStatus::Processing)
        ->and($row->outcome_unknown)->toBeTrue()
        ->and($row->attempted_at->equalTo(now()))->toBeTrue();
});

it('resends with the same key after a worker died between the send and the result, and completes once', function () {
    $cashOut = redeliveryCase();
    $claimed = app(CashOutService::class)->claim($cashOut);
    $key = app(CashOutService::class)->payoutKey($claimed);
    $this->gateway->sendPayout($claimed, $key);
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_redelivered'));

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    deliverPayout($cashOut);

    expect($this->gateway->keys())->toBe([$key, $key])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1);
    PF::assertLedgerClean();
});

it('resends with the same key after recording the result failed, and completes once', function () {
    $cashOut = redeliveryCase();
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_record_failed'), RecordingGateway::paid('rec_po_record_failed'));
    PF::failAfterSql('/^insert into `ledger_entries`/');

    expect(fn () => deliverPayout($cashOut))->toThrow(RuntimeException::class);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->fresh()->outcome_unknown)->toBeTrue()
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toBe([]);

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    deliverPayout($cashOut);

    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:0"])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1);
    PF::assertLedgerClean();
});

it('does not resend a claim younger than the job timeout', function () {
    $cashOut = redeliveryCase();
    app(CashOutService::class)->claim($cashOut);

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS - 1)->seconds();
    deliverPayout($cashOut);

    expect($this->gateway->payouts)->toBe([]);
});

it('clears the unknown outcome once the provider accepts the payout with a ref', function () {
    $cashOut = redeliveryCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_accepted_clear'));

    deliverPayout($cashOut);

    expect($cashOut->fresh()->outcome_unknown)->toBeFalse();
    $this->travel(1)->hours();
    deliverPayout($cashOut);
    expect($this->gateway->payouts)->toHaveCount(1);
});

it('times the job out above the gateway HTTP timeout and below every queue retry_after', function () {
    $job = new ProcessCashOut(redeliveryCase());

    expect($job->timeout)->toBe(ProcessCashOut::TIMEOUT_SECONDS)
        ->and(ProcessCashOut::TIMEOUT_SECONDS)->toBeGreaterThan(PaymentGateway::HTTP_TIMEOUT_SECONDS)
        ->and((int) config('queue.connections.redis.retry_after'))->toBeGreaterThan(ProcessCashOut::TIMEOUT_SECONDS)
        ->and((int) config('queue.connections.database.retry_after'))->toBeGreaterThan(ProcessCashOut::TIMEOUT_SECONDS)
        ->and((int) config('horizon.defaults.supervisor-1.timeout'))->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and(min(...(new ProcessCashOut(redeliveryCase()))->backoff))->toBeGreaterThan(ProcessCashOut::TIMEOUT_SECONDS);
});

it('gives every Horizon supervisor a worker timeout above the job timeout and below retry_after', function () {
    $default = (int) config('horizon.defaults.supervisor-1.timeout');
    $timeouts = ['defaults' => $default];
    foreach ((array) config('horizon.environments') as $environment => $supervisors) {
        foreach ((array) $supervisors as $name => $settings) {
            $timeouts["{$environment}.{$name}"] = (int) ($settings['timeout'] ?? config("horizon.defaults.{$name}.timeout", $default));
        }
    }

    foreach ($timeouts as $supervisor => $timeout) {
        expect($timeout)->toBeGreaterThan(ProcessCashOut::TIMEOUT_SECONDS, $supervisor)
            ->and($timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'), $supervisor);
    }
    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThan(ProcessCashOut::TIMEOUT_SECONDS);
});
