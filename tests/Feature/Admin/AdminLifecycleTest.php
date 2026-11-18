<?php

use App\Enums\CashOutStatus;
use App\Enums\TaskStatus;
use App\Jobs\RefundFailedPayouts;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\CashOut;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: the 8a lifecycle end to end over real HTTP. The poster
| reports a problem on the app, the worker answers, an admin signs in with
| password and TOTP, reads the dispute and splits it; both parties see the
| ruling and the note, the ledger balances and ratings open.
| 300-point task: split 200 → worker 190 (fee 10), poster 100 back.
|
| Plan task 18, part 2: the owner creates an admin over real HTTP; the admin
| signs in with the temporary password, sets their own, enrols 2FA, and
| requests a ₱1,500 correction, which waits for a second approval; the
| owner approves it; the ledger balances and the log names both.
*/

it('runs a dispute from the app report to the admin split and the ratings', function () {
    R::boot('tasks.dispute', 'disputes.statement', 'disputes.show', 'tasks.rating');
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);

    $ulid = R::dispute($poster, $task)->assertCreated()->json('data.ulid');
    R::statement($worker, $ulid, ['statement' => 'Natapos ko po ang lahat ng hiniling.'])->assertOk();

    $admin = AF::staff('admin');
    AF::signIn($admin)->assertRedirect('/admin');
    $page = AF::get(null, "/admin/disputes/{$ulid}");
    AF::assertPage($page, 'Admin/Disputes/Show');
    expect(AF::props($page)['can_resolve'])->toBeTrue();

    $workerBefore = WF::wallet($worker)->available;
    $posterBefore = WF::wallet($poster)->available;
    $note = 'Kalahati lang ng sasakyan ang nahugasan ayon sa mga larawan.';
    // A ruling needs a recent password confirmation since 9b (decision 0009 Q10).
    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], "/admin/disputes/{$ulid}")->assertRedirect();
    AF::assertFlashSuccess(AF::post(null, "/admin/disputes/{$ulid}/resolve", ['outcome' => 'split', 'worker_share' => 200, 'note' => $note], "/admin/disputes/{$ulid}"));

    foreach ([$poster, $worker] as $party) {
        $shown = R::showDispute($party, $ulid)->assertOk();
        expect($shown->json('data.status'))->toBe('resolved')
            ->and($shown->json('data.outcome'))->toBe('split')
            ->and($shown->json('data.admin_note'))->toBe($note);
    }

    expect(WF::wallet($worker)->available - $workerBefore)->toBe(190)
        ->and(WF::wallet($poster)->available - $posterBefore)->toBe(100)
        ->and(WF::wallet($poster)->locked)->toBe(0)
        ->and($task->fresh()->status)->toBe(TaskStatus::Completed);
    W::assertLedgerClean();
    R::assertTaskTrustInvariants($task);

    R::rate($poster, $task, 3, 'Kulang ang trabaho.')->assertCreated();
    R::rate($worker, $task, 4)->assertCreated();
});

it('runs a staff account from creation to a second-approved ₱1,500 adjustment', function () {
    R::boot();
    $owner = AF::staff('owner');
    $user = T::poster(4000);
    $newPassword = 'Bagong-Password-Para-Sa-2027';

    AF::signIn($owner)->assertRedirect('/admin');
    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/staff')->assertRedirect();
    $created = AF::post(null, '/admin/staff', ['name' => 'Mara Santos', 'email' => 'mara@bayanihan.test', 'role' => 'admin', 'reason' => 'Second admin for the pilot'], '/admin/staff');
    $created->assertRedirect();
    $temporary = AF::props(AF::get(null, (string) $created->headers->get('Location')))['flash']['temporary_password'];
    $admin = AdminUser::query()->where('email', 'mara@bayanihan.test')->sole();
    $this->post('/admin/logout');

    AF::signIn($admin, $temporary)->assertRedirect('/admin');
    AF::get(null, '/admin')->assertRedirect('/admin/password/change');
    AF::post(null, '/admin/password/change', ['current_password' => $temporary, 'password' => $newPassword, 'password_confirmation' => $newPassword], '/admin/password/change')->assertRedirect();
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));

    AF::post(null, '/admin/user/confirm-password', ['password' => $newPassword], '/admin/user/confirm-password')->assertRedirect();
    app('auth')->forgetGuards();
    $this->post('/admin/user/two-factor-authentication')->assertRedirect();
    app('auth')->forgetGuards();
    $this->post('/admin/user/confirmed-two-factor-authentication', ['code' => AF::totp($admin)])->assertRedirect();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');

    $key = AF::props(AF::get(null, "/admin/adjustments/create?user={$user->ulid}"))['idempotency_key'];
    AF::assertFlashSuccess(AF::post(null, '/admin/adjustments', ['user' => $user->ulid, 'amount' => -1500, 'reason' => 'Duplicate GCash cash-in', 'idempotency_key' => $key], '/admin/adjustments/create'));
    $request = DB::table('adjustment_requests')->sole();
    expect($request->status)->toBe('pending')
        ->and(WF::wallet($user)->available)->toBe(4000);
    $this->post('/admin/logout');

    // The owner signs in again inside the same 30-second TOTP window, and Fortify refuses a code used before.
    Cache::forget('fortify.2fa_codes.'.md5(AF::totp($owner)));
    AF::signIn($owner)->assertRedirect('/admin');
    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/adjustments')->assertRedirect();
    AF::assertFlashSuccess(AF::post(null, "/admin/adjustments/{$request->ulid}/approve", [], '/admin/adjustments'));

    expect(WF::wallet($user)->available)->toBe(2500)
        ->and(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBe('executed');
    $log = AdminLog::query()->where('action', 'adjustment')->sole();
    expect($log->admin_user_id)->toBe($admin->id)
        ->and($log->approved_by)->toBe($owner->id)
        ->and($log->amount)->toBe(-1500);
    W::assertLedgerClean();
});

/*
| Plan task 16, part 3 (9b) over real HTTP: a user's payout fails; an admin
| signs in, confirms the password and retries it from the failed-payouts
| queue; it is paid. The next day's payout fails too and nobody acts: the
| hourly job refunds it after 24 hours. Then the user cashes out points
| bought two hours earlier: the cash-out is held with a fast_cash_out flag,
| the app shows it as processing, the admin clears the flag and it is paid.
| The provider answers through the RecordingGateway; payout events come in
| through the signed webhook endpoint.
*/

it('runs a failed payout to a staff retry, an auto-refund and a cleared fast cash-out', function () {
    PF::boot('wallet.cash-outs.store', 'wallet.cash-outs.show', 'webhooks.store');
    $gateway = RecordingGateway::install();
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $admin = AF::staff('admin');

    // 1. A definite failure, retried by staff, then paid by the provider's event.
    $gateway->willAnswer(RecordingGateway::failed('account_invalid'), RecordingGateway::accepted('rec_po_life_retry'));
    $first = PF::cashOut($user, 1000, $account)->assertCreated()->json('data.ulid');
    expect(PF::showCashOut($user, $first)->json('data.status'))->toBe('failed');
    $this->travel(30)->minutes();

    AF::signIn($admin)->assertRedirect('/admin');
    $row = collect(AF::listOf(AF::props(AF::get(null, '/admin/cash-outs?status=failed')), 'cash_outs'))->firstWhere('ulid', $first);
    expect($row['can_retry'])->toBeTrue();
    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/cash-outs?status=failed')->assertRedirect();
    AF::assertFlashSuccess(AF::post(null, "/admin/cash-outs/{$first}/retry", ['reason' => 'Number corrected by the user'], '/admin/cash-outs?status=failed'));

    PF::payoutEvent(CashOut::query()->where('ulid', $first)->sole())[0]->assertOk();
    expect(PF::showCashOut($user, $first)->json('data.status'))->toBe('paid')
        ->and($gateway->keys())->toBe(["payout:{$first}:0", "payout:{$first}:1"]);

    // 2. The next day's payout fails and nobody acts: refunded automatically after 24 hours.
    $this->travel(1)->days();
    $gateway->willAnswer(RecordingGateway::failed('account_closed'));
    $second = PF::cashOut($user, 500, $account)->assertCreated()->json('data.ulid');
    $this->travel(25)->hours();
    app()->call([new RefundFailedPayouts, 'handle']);
    expect(PF::showCashOut($user, $second)->json('data.status'))->toBe('refunded');

    // 3. Points bought two hours ago and cashed out at once: held, flagged, cleared, paid.
    $this->travel(1)->days();
    PF::fundHoursAgo($user, 800, 2);
    $gateway->willAnswer(RecordingGateway::paid('rec_po_life_fast'));
    $third = PF::cashOut($user->fresh(), 800, $account)->assertCreated()->json('data.ulid');
    expect(PF::showCashOut($user, $third)->json('data.status'))->toBe('processing')
        ->and(CashOut::query()->where('ulid', $third)->sole()->status)->toBe(CashOutStatus::Held);

    // Days have passed since the admin's last request, so the console session idled out; they come back fresh.
    session()->forget('admin.last_seen_at');
    AF::actingAs($admin);
    $flag = collect(AF::listOf(AF::props(AF::get(null, '/admin/fraud-flags')), 'flags'))->firstWhere('kind', 'fast_cash_out');
    expect($flag)->not->toBeNull();
    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/fraud-flags')->assertRedirect();
    AF::assertFlashSuccess(AF::post(null, "/admin/fraud-flags/{$flag['ulid']}/clear", ['reason' => 'Called the user: cash-in for a cancelled task'], '/admin/fraud-flags'));
    expect(PF::showCashOut($user, $third)->json('data.status'))->toBe('paid');

    expect(AdminLog::query()->where('action', 'payout_retry')->count())->toBe(1)
        ->and(AdminLog::query()->where('action', 'fraud_clear')->count())->toBe(1)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(0)
        ->and(WF::wallet($user)->available)->toBe(3000 - 1000 + 800 - 800);
    W::assertLedgerClean();
    $this->artisan('ledger:check')->assertSuccessful();
});
