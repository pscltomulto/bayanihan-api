<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Jobs\ExpireTasks;
use App\Models\Application;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 14 and Q20: open tasks past the deadline (any moderation) are
| cancelled with reason expired and fully refunded; pending and not selected
| applications expire and those applicants are told; no standing penalty (S3).
*/

beforeEach(fn () => W::boot());

function runExpiry(): void
{
    app()->call([new ExpireTasks, 'handle']);
}

/**
 * An open task with locked points whose deadline passed an hour ago.
 *
 * @param  array<string, mixed>  $attributes
 */
function pastDeadline(array $attributes = []): Task
{
    $task = A::lockedTask(T::poster(1000), 300, $attributes);
    DB::table('tasks')->where('id', $task->id)->update(['deadline_at' => now()->subHour()]);

    return $task->fresh();
}

it('expires an open task past the deadline: cancelled, reason expired, refunded, applications expired, everyone told', function () {
    $task = pastDeadline();
    $pairs = A::pendingApplicants($task, 3, ['created_at' => now()->subHours(3), 'shortlisted' => true]);
    $wallet = WF::wallet($task->poster_id);
    $this->freezeSecond();

    runExpiry();

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBe(TaskCancelReason::Expired)
        ->and($fresh->cancelled_at->toIso8601ZuluString())->toBe(now()->utc()->toIso8601ZuluString())
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applicant_count)->toBe(0)
        ->and($fresh->shortlist_count)->toBe(0)
        ->and($fresh->version)->toBe($task->version + 1)
        ->and(WF::wallet($task->poster_id)->available)->toBe($wallet->available + 300)
        ->and(WF::wallet($task->poster_id)->locked)->toBe($wallet->locked - 300)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Expired)->count())->toBe(3)
        ->and(A::noticeCount($task->poster_id, 'task_expired'))->toBe(1)
        ->and(A::noticeCount(null, 'task_expired'))->toBe(4);

    foreach ($pairs as [$worker]) {
        expect(A::noticeCount($worker, 'task_expired'))->toBe(1);
    }

    W::assertGroupsBalanced($task);
    W::assertLedgerClean();
    A::assertInvariants($task);
});

it('never lowers the poster standing on expiry, even after starring applicants past the grace (S3)', function () {
    $task = pastDeadline();
    A::pendingApplicants($task, 2, ['created_at' => now()->subHours(3), 'shortlisted' => true, 'poster_questions' => 1]);

    runExpiry();

    expect(A::standing($task->poster_id))->toBe(100)
        ->and(A::noticeCount($task->poster_id, 'standing_lowered'))->toBe(0)
        ->and(A::dropouts($task->poster_id))->toBe(0);
});

it('pushes task_expired to the poster and the applicants devices', function () {
    $task = pastDeadline();
    [[$worker]] = A::pendingApplicants($task, 1);
    W::devices($task->poster, 1);
    W::devices($worker, 1);

    runExpiry();

    expect(W::pushKinds($task->poster))->toBe(['task_expired'])
        ->and(W::pushKinds($worker))->toBe(['task_expired']);
});

it('leaves a task with a future deadline alone', function () {
    $task = A::lockedTask(T::poster(1000));

    runExpiry();

    expect($task->fresh()->status)->toBe(TaskStatus::Open)
        ->and($task->fresh()->version)->toBe($task->version);
});

it('leaves a task that is :dataset past its deadline alone (Q10, Q20)', function (TaskStatus $status) {
    [$poster, $worker] = W::pair();
    $task = $status === TaskStatus::Assigned ? W::assigned($poster, $worker) : W::started($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['deadline_at' => now()->subHour()]);

    runExpiry();

    expect($task->fresh()->status)->toBe($status)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(0);
})->with([TaskStatus::Assigned, TaskStatus::InProgress]);

it('expires and refunds a held or hidden open task too (:dataset)', function (TaskModeration $moderation) {
    $task = pastDeadline(['moderation' => $moderation]);

    runExpiry();

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1);
})->with([TaskModeration::Held, TaskModeration::Hidden]);

it('skips a soft-deleted task', function () {
    $task = pastDeadline();
    DB::table('tasks')->where('id', $task->id)->update(['deleted_at' => now()]);

    runExpiry();

    expect(DB::table('tasks')->where('id', $task->id)->value('status'))->toBe('open')
        ->and(T::ledgerGroups($task, 'refund'))->toBe(0);
});

it('writes nothing on a second run', function () {
    $task = pastDeadline();
    A::pendingApplicants($task, 2);
    runExpiry();
    $rows = DB::table('ledger_entries')->count();
    $notices = DB::table('notifications')->count();
    $version = $task->fresh()->version;

    runExpiry();

    expect(DB::table('ledger_entries')->count())->toBe($rows)
        ->and(DB::table('notifications')->count())->toBe($notices)
        ->and($task->fresh()->version)->toBe($version)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1);
});

it('skips a task the poster cancelled before the job reached it, with no second refund', function () {
    $task = pastDeadline();
    app(TaskService::class)->cancel($task->poster, $task);

    runExpiry();

    expect($task->fresh()->cancel_reason)->not->toBe(TaskCancelReason::Expired)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(A::noticeCount(null, 'task_expired'))->toBe(0);
    W::assertLedgerClean();
});

it('closes the task to applying and accepting once expired', function () {
    $task = pastDeadline();
    [[, $application]] = A::pendingApplicants($task, 1);

    runExpiry();

    assertErrorShape(A::apply(A::worker(), $task), 404, 'NOT_FOUND');
    assertErrorShape(A::accept($task->poster, $application), 409, 'INVALID_TRANSITION');
});

it('expires a reopened task whose deadline passed, and its not selected applicants are told', function () {
    $task = pastDeadline(['reopen_count' => 1, 'reopened_at' => now()->subHours(2)]);
    $notSelected = A::worker();
    A::application($task, $notSelected, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()->subHours(3)]);
    [[$pending]] = A::pendingApplicants($task, 1);

    runExpiry();

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Expired)->count())->toBe(2)
        ->and(A::noticeCount($notSelected, 'task_expired'))->toBe(1)
        ->and(A::noticeCount($pending, 'task_expired'))->toBe(1);
});

it('does not tell applicants who withdrew before the expiry', function () {
    $task = pastDeadline();
    $withdrawn = A::worker();
    A::application($task, $withdrawn, ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()->subHours(2)]);

    runExpiry();

    expect(A::noticeCount($withdrawn, 'task_expired'))->toBe(0)
        ->and(Application::query()->where('worker_id', $withdrawn->id)->value('status'))->toBe(ApplicationStatus::Withdrawn);
});
