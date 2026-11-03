<?php

use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 12: POST /tasks/{ulid}/confirm by the poster, proof_submitted ->
| completed (completed_by poster). A completed task replays 200 whatever
| completed it; the ledger key settle:task:{id} makes any retry a no-op.
*/

beforeEach(fn () => W::boot('tasks.confirm'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function confirmWorld(): array
{
    [$poster, $worker] = W::pair(90, 96);
    $poster->forceFill(['display_name' => 'Ana'])->save();

    return ['poster' => $poster->fresh(), 'worker' => $worker, 'task' => W::proofSubmitted($poster, $worker, ['title' => 'Car wash sa Piapi'])];
}

it('confirms: 200 Task completed by the poster, balances paid, standings +2, both told', function () {
    $w = confirmWorld();
    W::devices($w['worker'], 1);
    W::devices($w['poster'], 1);
    $posterWallet = WF::wallet($w['poster']);
    $workerWallet = WF::wallet($w['worker']);

    $response = W::confirm($w['poster'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($response->json('data.status'))->toBe('completed')
        ->and($response->json('data.completed_by'))->toBe('poster')
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($fresh->status)->toBe(TaskStatus::Completed)
        ->and($fresh->version)->toBe($w['task']->version + 1)
        ->and(WF::wallet($w['poster'])->locked)->toBe($posterWallet->locked - 300)
        ->and(WF::wallet($w['worker'])->available)->toBe($workerWallet->available + 285)
        ->and(W::settleGroups($w['task']))->toBe(1)
        ->and(A::standing($w['poster']))->toBe(92)
        ->and(A::standing($w['worker']))->toBe(98)
        ->and(A::noticeCount($w['poster'], 'completed'))->toBe(1)
        ->and(A::noticeCount($w['worker'], 'completed'))->toBe(1)
        ->and(W::pushKinds($w['poster']))->toBe(['completed'])
        ->and(W::pushKinds($w['worker']))->toBe(['completed'])
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->pluck('body')->all())->toBe(['Ana confirmed the task.']);
    W::assertGroupsBalanced($w['task']);
    W::assertLedgerClean();
});

it('replays 200 after the auto-release already ran: completed_by stays auto_release, nothing new', function () {
    $w = confirmWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['auto_release_at' => now()->subMinute()]);
    app(TaskService::class)->autoRelease($w['task']->fresh());
    $state = WF::state();
    $version = $w['task']->fresh()->version;

    $response = W::confirm($w['poster'], $w['task'])->assertOk();

    expect($response->json('data.completed_by'))->toBe('auto_release')
        ->and($w['task']->fresh()->version)->toBe($version)
        ->and(WF::state())->toBe($state)
        ->and(W::settleGroups($w['task']))->toBe(1)
        ->and(A::noticeCount($w['poster'], 'completed'))->toBe(1)
        ->and(A::standing($w['poster']))->toBe(92);
});

it('pays once when the poster confirms twice', function () {
    $w = confirmWorld();

    W::confirm($w['poster'], $w['task'])->assertOk();
    $state = WF::state();
    W::confirm($w['poster'], $w['task'])->assertOk();

    expect(WF::state())->toBe($state)
        ->and(W::settleGroups($w['task']))->toBe(1)
        ->and(A::noticeCount($w['worker'], 'completed'))->toBe(1)
        ->and(A::standing($w['worker']))->toBe(98)
        ->and((int) W::stats($w['worker'])->tasks_done)->toBe(1);
});

it('pays once for the same Idempotency-Key twice, and a different key on a completed task replays too', function () {
    $w = confirmWorld();

    W::confirm($w['poster'], $w['task'], 'confirm-key-0001')->assertOk();
    W::confirm($w['poster'], $w['task'], 'confirm-key-0001')->assertOk();
    W::confirm($w['poster'], $w['task'], 'confirm-key-0002')->assertOk();

    expect(W::settleGroups($w['task']))->toBe(1)
        ->and(DB::table('ledger_entries')->where('task_id', $w['task']->id)->where('type', 'task_payout')->count())->toBe(1);
});

it('refuses a confirm while the task is :dataset with 409 INVALID_TRANSITION and pays nothing', function (TaskStatus $status) {
    $w = confirmWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status->value]);
    $state = WF::state();

    $response = W::confirm($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and(WF::state())->toBe($state);
})->with([TaskStatus::InProgress, TaskStatus::Assigned, TaskStatus::Cancelled, TaskStatus::Disputed]);

it('refuses a confirm of an open task with 409 INVALID_TRANSITION', function () {
    $task = A::lockedTask(T::poster(1000));

    assertErrorShape(W::confirm($task->poster, $task), 409, 'INVALID_TRANSITION');
});

it('refuses the worker with 403 and a stranger with 404', function () {
    $w = confirmWorld();

    assertErrorShape(W::confirm($w['worker'], $w['task']), 403, 'FORBIDDEN');
    assertErrorShape(W::confirm(A::worker(), $w['task']), 404, 'NOT_FOUND');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::ProofSubmitted);
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED, and the auto-release still pays later', function () {
    $w = confirmWorld();
    $w['poster']->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(W::confirm($w['poster'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    $this->travel(25)->hours();
    app(TaskService::class)->autoRelease($w['task']->fresh());

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Completed)
        ->and(W::settleGroups($w['task']))->toBe(1);
});
