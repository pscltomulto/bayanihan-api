<?php

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\SendFakeWebhook;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\Task;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 11: the 9a money path end to end over real HTTP, with the real
| FakeGateway. A poster buys ₱500 through the fake checkout page, the signed
| webhook the fake sends travels over the Http client into the app's own
| webhook route, the poster posts a ₱500 task, the worker is accepted and
| confirmed, adds a GCash account, waits out the cooldown and cashes out
| ₱475; the payout job sends it and the fake's payout.paid event completes it.
|
| SendFakeWebhook and ProcessCashOut are held on a fake queue and run by the
| test in order (the queue worker's job); everything else runs as in
| production. The Http fake forwards each webhook request to the app
| unchanged (method, path, signature header, raw body).
| The task's work steps (start, proof) are not what this test is about and
| are set with a plain update, as the Phase 6 fixtures do.
*/

beforeEach(function () {
    PF::boot('wallet.show', 'wallet.history', 'wallet.cash-ins.store', 'wallet.cash-ins.show', 'wallet.cash-outs.store', 'wallet.cash-outs.show', 'wallet.payout-accounts.store', 'webhooks.store');
    Queue::fake([SendFakeWebhook::class, ProcessCashOut::class]);
    $this->delivered = [];
});

/**
 * Run every SendFakeWebhook pushed and not yet run; its request reaches the app's webhook route.
 *
 * @return list<int> status codes the app answered
 */
function deliverFakeWebhooks(): array
{
    $statuses = [];
    Http::fake(function (HttpRequest $request) use (&$statuses) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $response = test()->call($request->method(), $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_FAKE_SIGNATURE' => (string) ($request->header('Fake-Signature')[0] ?? ''),
        ], $request->body());
        $statuses[] = $response->status();

        return Http::response((string) $response->getContent(), $response->status());
    });

    foreach (Queue::pushed(SendFakeWebhook::class) as $job) {
        if (in_array(spl_object_id($job), test()->delivered, true)) {
            continue;
        }

        test()->delivered = [...test()->delivered, spl_object_id($job)];
        app()->call([$job, 'handle']);
    }

    return $statuses;
}

it('runs cash-in, a task, a payout account and a cash-out end to end with the ledger balanced at every step', function () {
    $poster = PF::tierOne();
    $worker = PF::tierTwo();

    // 1. Cash-in through the fake checkout page; only the signed webhook credits.
    $cashInUlid = PF::cashIn($poster, 500, 'gcash', 'lifecycle-buy-500')->assertCreated()->json('data.ulid');
    $checkoutUrl = CashIn::query()->where('ulid', $cashInUlid)->sole()->checkout_url;
    expect((string) $this->get($checkoutUrl)->assertOk()->getContent())->toContain('512.50');
    expect($this->post($checkoutUrl, ['outcome' => 'pay'])->status())->toBeLessThan(400);
    expect(CashIn::query()->where('ulid', $cashInUlid)->sole()->status)->toBe(CashInStatus::Pending);

    expect(deliverFakeWebhooks())->toBe([200]);
    PF::showCashIn($poster, $cashInUlid)->assertOk()->assertJsonPath('data.status', 'paid');
    PF::wallet($poster)->assertOk()->assertJsonPath('data.available', 500);
    PF::assertLedgerClean();

    // 2. Post a ₱500 task, accept the worker, confirm the work.
    $taskUlid = T::post($poster, T::payload(['points' => 500]))->assertCreated()->json('data.ulid');
    $applicationUlid = A::apply($worker, $taskUlid)->assertCreated()->json('data.ulid');
    A::accept($poster, $applicationUlid)->assertOk();
    DB::table('tasks')->where('ulid', $taskUlid)->update([
        'status' => 'proof_submitted', 'started_at' => now(), 'proof_submitted_at' => now(), 'auto_release_at' => now()->addDay(), 'version' => DB::raw('version + 1'),
    ]);
    W::confirm($poster, $taskUlid)->assertOk();
    $fee = max(intdiv(500 * 5, 100), 10);
    PF::wallet($worker)->assertOk()->assertJsonPath('data.available', 500 - $fee);
    PF::assertLedgerClean();

    // 3. The worker adds a GCash account and waits out the cooldown.
    PF::addAccount($worker, '09171234567', 'gcash')->assertCreated();
    $account = $worker->payoutAccounts()->sole();
    assertErrorShape(PF::cashOut($worker, 500 - $fee, $account), 409, 'PAYOUT_ACCOUNT_COOLING_DOWN');
    $this->travel(24)->hours();

    // 4. Cash out ₱475: requested, the job sends it, payout.paid completes it.
    $cashOutUlid = PF::cashOut($worker, 500 - $fee, $account, 'lifecycle-cash-out')->assertCreated()->json('data.ulid');
    PF::wallet($worker)->assertOk()->assertJsonPath('data.pending_cash_out', 500 - $fee)->assertJsonPath('data.available', 0);
    Queue::assertPushed(ProcessCashOut::class, 1);

    foreach (Queue::pushed(ProcessCashOut::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(CashOut::query()->where('ulid', $cashOutUlid)->sole()->status)->toBe(CashOutStatus::Processing);
    PF::showCashOut($worker, $cashOutUlid)->assertOk()->assertJsonPath('data.status', 'processing');

    expect(deliverFakeWebhooks())->toBe([200]);

    $cashOut = CashOut::query()->where('ulid', $cashOutUlid)->sole();
    expect($cashOut->status)->toBe(CashOutStatus::Paid)
        ->and($cashOut->fee)->toBe(15)
        ->and($cashOut->net_amount)->toBe(500 - $fee - 15);
    PF::showCashOut($worker, $cashOutUlid)->assertOk()->assertJsonPath('data.status', 'paid');
    expect(PF::balances($worker))->toBe(['available' => 0, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(PF::balances($poster))->toBe(['available' => 0, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(Task::query()->where('ulid', $taskUlid)->sole()->status->value)->toBe('completed');

    // 5. History tells each step; the ledger balances; each notice went once.
    expect(array_column(PF::history($poster)->assertOk()->json('data'), 'kind'))->toBe(['task_settled', 'task_posted', 'cash_in'])
        ->and(array_column(PF::history($worker)->assertOk()->json('data'), 'kind'))->toBe(['cash_out_paid', 'cash_out_requested', 'task_paid'])
        ->and(A::noticeCount($poster, 'cash_in_paid'))->toBe(1)
        ->and(A::noticeCount($worker, 'payout_account_added'))->toBe(1)
        ->and(A::noticeCount($worker, 'cash_out_paid'))->toBe(1);
    PF::assertLedgerClean();
    expect(Artisan::call('ledger:check'))->toBe(0);
});

it('refunds a payout to an account ending 0000 a day later and lets the user cash out again that day', function () {
    [$user] = PF::tierTwoWithAccount(2000, '09170000000');
    $account = $user->payoutAccounts()->sole();

    $ulid = PF::cashOut($user, 1000, $account)->assertCreated()->json('data.ulid');
    foreach (Queue::pushed(ProcessCashOut::class) as $job) {
        app()->call([$job, 'handle']);
    }
    $cashOut = CashOut::query()->where('ulid', $ulid)->sole();
    expect($cashOut->status)->toBe(CashOutStatus::Failed)
        ->and($cashOut->failure_reason)->toBe('account_invalid');
    PF::showCashOut($user, $ulid)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure_reason', 'account_invalid');

    $this->travel(24)->hours();
    app()->call([new RefundFailedPayouts, 'handle']);

    PF::showCashOut($user, $ulid)->assertJsonPath('data.status', 'refunded');
    expect(PF::balances($user))->toBe(['available' => 2000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(1);
    PF::cashOut($user, 1000, $account)->assertCreated();
    PF::assertLedgerClean();
});

it('keeps an account ending 1111 processing with an unknown outcome, resent with the same key, never refunded', function () {
    [$user] = PF::tierTwoWithAccount(2000, '09171111111');
    $account = $user->payoutAccounts()->sole();
    $ulid = PF::cashOut($user, 1000, $account)->assertCreated()->json('data.ulid');

    foreach (Queue::pushed(ProcessCashOut::class) as $job) {
        app()->call([$job, 'handle']);
    }
    $this->travel(3)->days();
    app()->call([new RefundFailedPayouts, 'handle']);

    $cashOut = CashOut::query()->where('ulid', $ulid)->sole();
    expect($cashOut->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->outcome_unknown)->toBeTrue()
        ->and(PF::balances($user)['pending_cash_out'])->toBe(1000);
    PF::showCashOut($user, $ulid)->assertJsonPath('data.status', 'processing');
    PF::assertLedgerClean();
});

it('fails an account ending 2222 after acceptance through the payout.failed event', function () {
    [$user] = PF::tierTwoWithAccount(2000, '09172222222');
    $account = $user->payoutAccounts()->sole();
    $ulid = PF::cashOut($user, 1000, $account)->assertCreated()->json('data.ulid');

    foreach (Queue::pushed(ProcessCashOut::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(deliverFakeWebhooks())->toBe([200]);

    expect(CashOut::query()->where('ulid', $ulid)->sole()->status)->toBe(CashOutStatus::Failed)
        ->and(PF::balances($user)['pending_cash_out'])->toBe(1000);
    PF::assertLedgerClean();
});
