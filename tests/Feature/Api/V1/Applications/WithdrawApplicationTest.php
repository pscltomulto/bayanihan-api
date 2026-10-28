<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * @return array{0: Task, 1: User, 2: Application}
 */
function withdrawWorld(array $applicationAttributes = []): array
{
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker, $applicationAttributes);

    return [$task, $worker, $application];
}

it('withdraws a pending application with 204 and an empty body', function () {
    [$task, $worker, $application] = withdrawWorld();

    $response = A::withdrawApplication($worker, $application);

    $response->assertNoContent();
    $fresh = $application->fresh();
    expect($response->getContent())->toBe('')
        ->and($fresh->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($fresh->decided_at)->not->toBeNull()
        ->and($fresh->shortlisted)->toBeFalse();
    A::assertInvariants($task);
});

it('counts the withdrawn application out of applicant_count and out of shortlist_count when it was starred', function () {
    [$task, $worker, $application] = withdrawWorld(['shortlisted' => true]);
    A::application($task, A::worker());
    expect($task->fresh()->applicant_count)->toBe(2)->and($task->fresh()->shortlist_count)->toBe(1);

    A::withdrawApplication($worker, $application)->assertNoContent();

    expect($task->fresh()->applicant_count)->toBe(1)
        ->and($task->fresh()->shortlist_count)->toBe(0);
    A::assertInvariants($task);
});

it('tells the poster once with applicant_withdrew, and not again on a retry', function () {
    [$task, $worker, $application] = withdrawWorld();

    A::withdrawApplication($worker, $application)->assertNoContent();
    A::withdrawApplication($worker, $application)->assertNoContent();

    $notices = A::notices($task->poster_id, 'applicant_withdrew');
    expect($notices)->toHaveCount(1)
        ->and($notices->sole()['data']['task_ulid'])->toBe($task->ulid)
        ->and(array_keys($notices->sole()['data']))->toEqualCanonicalizing(A::TASK_NOTICE_KEYS)
        ->and(A::noticeCount($worker))->toBe(0);
});

it('answers a retry with 204 and writes nothing', function () {
    [$task, $worker, $application] = withdrawWorld();
    A::withdrawApplication($worker, $application)->assertNoContent();
    $decidedAt = $application->fresh()->decided_at;
    $this->travel(5)->minutes();

    A::withdrawApplication($worker, $application)->assertNoContent();

    expect($application->fresh()->decided_at->equalTo($decidedAt))->toBeTrue()
        ->and($task->fresh()->applicant_count)->toBe(0);
});

it('refuses an application that is no longer pending with 409 APPLICATION_NOT_PENDING (:dataset)', function (ApplicationStatus $status) {
    [, $worker, $application] = withdrawWorld(['status' => $status, 'decided_at' => now()]);

    $response = A::withdrawApplication($worker, $application);

    assertErrorShape($response, 409, 'APPLICATION_NOT_PENDING');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and($application->fresh()->status)->toBe($status);
})->with([ApplicationStatus::Accepted, ApplicationStatus::NotSelected, ApplicationStatus::Expired, ApplicationStatus::Released]);

it('reopens a task closed as full when a slot frees up, and leaves one the poster closed shut (:dataset)', function (ApplicationsClosedReason $reason, bool $reopens) {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => $reason]);
    $pairs = A::pendingApplicants($task, 15);
    [$worker, $application] = $pairs[0];

    A::withdrawApplication($worker, $application)->assertNoContent();

    $fresh = $task->fresh();
    expect($fresh->applications_open)->toBe($reopens)
        ->and($fresh->applications_closed_reason)->toBe($reopens ? null : $reason)
        ->and($fresh->applicant_count)->toBe(14);
    A::assertInvariants($task);
})->with([
    'full reopens' => [ApplicationsClosedReason::Full, true],
    'poster_closed stays closed' => [ApplicationsClosedReason::PosterClosed, false],
]);

it('lets a new worker apply into the slot a withdrawal freed on a full task', function () {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::Full]);
    [[$worker, $application]] = A::pendingApplicants($task, 15);
    A::withdrawApplication($worker, $application)->assertNoContent();

    A::apply(A::worker(), $task)->assertCreated();

    expect($task->fresh()->applicant_count)->toBe(15)
        ->and($task->fresh()->applications_closed_reason)->toBe(ApplicationsClosedReason::Full);
});

it('does not change standing and moves no points', function () {
    [$task, $worker, $application] = withdrawWorld();
    $before = W::state();

    A::withdrawApplication($worker, $application)->assertNoContent();

    expect(A::standing($worker))->toBe(100)
        ->and(A::standing($task->poster_id))->toBe(100)
        ->and(A::noticeCount($worker, 'standing_lowered'))->toBe(0)
        ->and(W::state())->toBe($before);
});

it('does not let a worker apply again after withdrawing', function () {
    [$task, $worker, $application] = withdrawWorld();
    A::withdrawApplication($worker, $application)->assertNoContent();

    $response = A::apply($worker, $task);

    assertErrorShape($response, 409, 'ALREADY_APPLIED');
    expect($response->json('errors.application'))->toBe($application->ulid);
});

it('refuses the poster with 403, a stranger with 404 and a suspended applicant with 403 ACCOUNT_SUSPENDED', function () {
    [$task, $worker, $application] = withdrawWorld();

    A::withdrawApplication($task->poster, $application)->assertForbidden();
    assertErrorShape(A::withdrawApplication(A::worker(), $application), 404, 'NOT_FOUND');
    $worker->forceFill(['status' => UserStatus::Suspended])->save();
    assertErrorShape(A::withdrawApplication($worker, $application), 403, 'ACCOUNT_SUSPENDED');
    expect($application->fresh()->status)->toBe(ApplicationStatus::Pending);
});

it('answers 404 for an unknown or malformed application ulid and 401 without a token', function () {
    $worker = A::worker();

    A::withdrawApplication($worker, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    A::withdrawApplication($worker, 'not-a-ulid')->assertNotFound();
    [, , $application] = withdrawWorld();
    A::guest()->deleteJson("/api/v1/applications/{$application->ulid}")->assertUnauthorized();
    expect(Application::query()->whereKey($application->id)->value('status'))->toBe(ApplicationStatus::Pending);
});
