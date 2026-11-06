<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 9, Q9, D13: POST /admin/tasks/{ulid}/remove {reason} — an open
| task only (clean, held or hidden) is cancelled as admin_removed with one
| full refund group; pending applicants are told "cancelled" and their
| applications end. Assigned and later tasks go through a dispute instead
| (INVALID_TRANSITION). Owner and admin only. Log task_remove, amount =
| the points refunded.
*/

beforeEach(function () {
    R::boot();
    $this->poster = T::poster(1000);
    $this->task = A::lockedTask($this->poster, 400);
    $this->staff = AF::staff('admin');
});

function removeTask($staff, $task): TestResponse
{
    return AF::post($staff, "/admin/tasks/{$task->ulid}/remove", ['reason' => 'Prohibited item for sale']);
}

it('removes an open task: cancelled as admin_removed, all points back, applicants told, one log', function () {
    $applicant = A::worker();
    $application = A::application($this->task, $applicant);
    $before = WF::wallet($this->poster);

    AF::assertFlashSuccess(removeTask($this->staff, $this->task));

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Cancelled)
        ->and($task->cancel_reason?->value)->toBe('admin_removed')
        ->and($task->cancelled_at)->not->toBeNull()
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(WF::wallet($this->poster)->available)->toBe($before->available + 400)
        ->and(WF::wallet($this->poster)->locked)->toBe($before->locked - 400)
        ->and(A::noticeCount($applicant, 'cancelled'))->toBe(1)
        ->and($application->fresh()->status)->not->toBe(ApplicationStatus::Pending);
    AF::assertLogged($this->staff, 'task_remove', $task, ['status' => 'open'], ['status' => 'cancelled'], 400);
    W::assertGroupsBalanced($task);
    W::assertLedgerClean();
});

it('removes a held or hidden open task too (:dataset)', function (string $moderation) {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => $moderation]);

    AF::assertFlashSuccess(removeTask(AF::staff('owner'), $this->task));

    expect($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
})->with(['held', 'hidden']);

it('refuses to remove a task that already has a worker', function () {
    [$poster, $worker] = R::pair();
    $assigned = W::assigned($poster, $worker);
    $before = AF::state();

    AF::assertFlashError(removeTask($this->staff, $assigned), 'INVALID_TRANSITION');

    expect(AF::state())->toBe($before);
});

it('refuses a moderator with 403 and writes nothing', function () {
    $before = AF::state();

    AF::assertForbidden(removeTask(AF::staff('moderator'), $this->task));

    expect(AF::state())->toBe($before);
});

it('refuses the poster\'s own staff account', function () {
    $before = AF::state();

    AF::assertSelfRefused(removeTask(AF::staff('owner', linked: $this->poster), $this->task));

    expect(AF::state())->toBe($before);
});

it('needs a reason', function () {
    AF::post($this->staff, "/admin/tasks/{$this->task->ulid}/remove", [])->assertSessionHasErrors('reason');

    expect($this->task->fresh()->status)->toBe(TaskStatus::Open);
});

it('rolls back the cancel, the refund and the log when the request fails after the log write', function () {
    $before = AF::state();
    AF::failAfterLog();

    removeTask($this->staff, $this->task)->assertStatus(500);

    expect(AF::state())->toBe($before);
});

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = AF::state();

    AF::assertRedirectsToSetup(removeTask(AF::staff('admin', twoFactor: false), $this->task));
    AF::assertRedirectsToLogin(removeTask(AF::staff('admin', active: false), $this->task));

    expect(AF::state())->toBe($before);
});
