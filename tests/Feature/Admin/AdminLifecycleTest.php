<?php

use App\Enums\TaskStatus;
use App\Models\AdminLog;
use App\Models\AdminUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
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
