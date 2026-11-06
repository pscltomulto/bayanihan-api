<?php

use App\Enums\TaskStatus;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: the 8a lifecycle end to end over real HTTP. The poster
| reports a problem on the app, the worker answers, an admin signs in with
| password and TOTP, reads the dispute and splits it; both parties see the
| ruling and the note, the ledger balances and ratings open.
| 300-point task: split 200 → worker 190 (fee 10), poster 100 back.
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
