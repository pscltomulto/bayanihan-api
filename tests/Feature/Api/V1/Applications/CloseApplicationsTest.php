<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

it('closes applications with reason poster_closed and returns the task with its poster keys', function () {
    $task = A::task(T::poster(0));
    A::pendingApplicants($task, 2);

    $response = A::close($task->poster, $task)->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['ulid'])->toBe($task->ulid)
        ->and($data['status'])->toBe('open')
        ->and($data['applications_open'])->toBeFalse()
        ->and($data['applications_closed_reason'])->toBe('poster_closed')
        ->and($data['applicant_count'])->toBe(2)
        ->and($data['my_role'])->toBe('poster');
    $fresh = $task->fresh();
    expect($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::PosterClosed)
        ->and($fresh->version)->toBe($task->version);
});

it('answers a second close with 200 and writes nothing', function () {
    $task = A::task(T::poster(0));
    A::close($task->poster, $task)->assertOk();
    $before = $task->fresh();
    $this->travel(5)->minutes();

    A::close($task->poster, $task)->assertOk();

    $after = $task->fresh();
    expect($after->applications_closed_reason)->toBe(ApplicationsClosedReason::PosterClosed)
        ->and($after->updated_at->equalTo($before->updated_at))->toBeTrue()
        ->and($after->version)->toBe($before->version);
});

it('makes a task closed as full poster_closed, so a withdrawal no longer reopens it', function () {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::Full]);
    $pairs = A::pendingApplicants($task, 15);

    A::close($task->poster, $task)->assertOk();
    A::withdrawApplication($pairs[0][0], $pairs[0][1])->assertNoContent();

    $fresh = $task->fresh();
    expect($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::PosterClosed)
        ->and($fresh->applications_open)->toBeFalse();
});

it('refuses new applications after the close with 409 APPLICATIONS_CLOSED poster_closed', function () {
    $task = A::task(T::poster(0));
    A::close($task->poster, $task)->assertOk();

    $response = A::apply(A::worker(), $task);

    assertErrorShape($response, 409, 'APPLICATIONS_CLOSED');
    expect($response->json('errors'))->toBe(['reason' => 'poster_closed']);
});

it('still lets the poster pick from the pending applicants after the close', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 1);
    A::close($task->poster, $task)->assertOk();

    A::accept($task->poster, $application)->assertOk();

    expect($task->fresh()->worker_id)->toBe($worker->id);
});

it('refuses a task that is not open with 409 INVALID_TRANSITION (:dataset)', function (TaskStatus $status) {
    $task = A::task(T::poster(0), ['status' => $status, 'worker_id' => $status === TaskStatus::Cancelled ? null : A::worker()->id]);

    $response = A::close($task->poster, $task);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value]);
})->with([TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::Cancelled, TaskStatus::Completed]);

it('refuses an applicant and a stranger with 403 on an open task, and a stranger with 404 on a held one', function () {
    $task = A::task(T::poster(0));
    [[$worker]] = A::pendingApplicants($task, 1);
    $held = A::task(T::poster(0), ['moderation' => TaskModeration::Held]);

    assertErrorShape(A::close($worker, $task), 403, 'FORBIDDEN');
    assertErrorShape(A::close(A::worker(), $task), 403, 'FORBIDDEN');
    assertErrorShape(A::close(A::worker(), $held), 404, 'NOT_FOUND');
    A::close(A::worker(), '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    expect($task->fresh()->applications_open)->toBeTrue();
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED and requires authentication', function () {
    $task = A::task(T::poster(0));
    $task->poster->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(A::close($task->poster, $task), 403, 'ACCOUNT_SUSPENDED');
    A::guest()->postJson("/api/v1/tasks/{$task->ulid}/applications/close")->assertUnauthorized();
    expect($task->fresh()->applications_open)->toBeTrue();
});

it('changes no application, no standing and no points', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 2);
    $before = W::state();

    A::close($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::notices()->where('kind', 'standing_lowered')->count())->toBe(0)
        ->and(W::state())->toBe($before)
        ->and(Application::query()->where('status', ApplicationStatus::Pending)->count())->toBe(2);
    A::assertInvariants($task);
});

it('keeps applications closed after a dropout reopens a task the poster had closed (decision 0005 #25)', function () {
    $task = A::lockedTask();
    [[$worker, $application], [, $other]] = A::pendingApplicants($task, 2);
    A::close($task->poster, $task)->assertOk();
    A::accept($task->poster, $application)->assertOk();

    A::dropout($worker, $task)->assertOk();

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Open)
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::PosterClosed)
        ->and($other->fresh()->status)->toBe(ApplicationStatus::Pending);
    assertErrorShape(A::apply(A::worker(), $task), 409, 'APPLICATIONS_CLOSED');
    A::assertInvariants($task);
});

it('reopens applications after a dropout when the poster never closed them', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 2);
    A::accept($task->poster, $application)->assertOk();

    A::dropout($worker, $task)->assertOk();

    expect($task->fresh()->applications_open)->toBeTrue()
        ->and($task->fresh()->applications_closed_reason)->toBeNull();
});
