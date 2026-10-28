<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Models\TaskReleasedWorker;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot('tasks.show'));

function showTaskAs($viewer, $task)
{
    return T::get($viewer, "/api/v1/tasks/{$task->ulid}");
}

it('gives the poster every key of the task, worker and my_application null on an open task', function () {
    $task = A::task(T::poster(0), ['applications_closed_reason' => null, 'reopen_count' => 0]);

    $data = showTaskAs($task->poster, $task)->assertOk()->json('data');

    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['worker'])->toBeNull()
        ->and($data['my_application'])->toBeNull()
        ->and($data['applications_closed_reason'])->toBeNull()
        ->and($data['reopen_count'])->toBe(0);
});

it('shows the poster why applications closed and how often the task was reopened (:dataset)', function (ApplicationsClosedReason $reason) {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => $reason, 'reopen_count' => 1]);

    $data = showTaskAs($task->poster, $task)->assertOk()->json('data');

    expect($data['applications_closed_reason'])->toBe($reason->value)
        ->and($data['applications_open'])->toBeFalse()
        ->and($data['reopen_count'])->toBe(1);
})->with([ApplicationsClosedReason::Full, ApplicationsClosedReason::PosterClosed]);

it('keeps applications_closed_reason and reopen_count from everyone but the poster', function () {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::Full, 'reopen_count' => 2]);

    $data = showTaskAs(A::worker(), $task)->assertOk()->json('data');

    expect(array_keys($data))->toEqualCanonicalizing(array_values(array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS)))
        ->and($data)->not->toHaveKeys(['applications_closed_reason', 'reopen_count'])
        ->and($data['worker'])->toBeNull()
        ->and($data['my_application'])->toBeNull();
});

it('shows an applicant their application as {ulid, status} and no one else', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);

    $mine = showTaskAs($worker, $task)->assertOk()->json('data.my_application');
    $stranger = showTaskAs(A::worker(), $task)->assertOk()->json('data.my_application');
    $poster = showTaskAs($task->poster, $task)->assertOk()->json('data.my_application');

    expect($mine)->toEqual(['ulid' => $application->ulid, 'status' => 'pending'])
        ->and($stranger)->toBeNull()
        ->and($poster)->toBeNull();
});

it('shows the status of a withdrawn application in my_application', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker, ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    expect(showTaskAs($worker, $task)->assertOk()->json('data.my_application'))->toEqual(['ulid' => $application->ulid, 'status' => 'withdrawn']);
});

it('gives the poster the picked worker as a public block once the task is assigned', function () {
    $worker = A::worker(2, stats: ['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58]);
    [$task] = A::assigned(T::poster(0), $worker);

    $data = showTaskAs($task->poster, $task)->assertOk()->json('data');

    expect(array_keys($data['worker']))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and($data['worker']['ulid'])->toBe($worker->ulid)
        ->and($data['worker']['display_name'])->toBe($worker->display_name)
        ->and($data['worker']['verified'])->toBeTrue()
        ->and($data['worker']['rating_avg'])->toBe('4.8')
        ->and($data['worker']['rating_count'])->toBe(12)
        ->and($data['status'])->toBe('assigned')
        ->and($data['applications_closed_reason'])->toBe('accepted')
        ->and($data['my_role'])->toBe('poster')
        ->and($data['location']['landmark'])->toBe(T::LANDMARK);
    A::assertNoKeys($data['worker'], ['phone', 'legal_name', 'birth_date', 'tier', 'standing', 'standing_band']);
});

it('gives the accepted worker themself as worker, their application, the role and the exact pin', function () {
    $worker = A::worker();
    [$task, $application] = A::assigned(T::poster(0), $worker);

    $data = showTaskAs($worker, $task)->assertOk()->json('data');

    expect($data['worker']['ulid'])->toBe($worker->ulid)
        ->and($data['my_application'])->toEqual(['ulid' => $application->ulid, 'status' => 'accepted'])
        ->and($data['my_role'])->toBe('worker')
        ->and($data['location']['landmark'])->toBe(T::LANDMARK)
        ->and($data)->not->toHaveKeys(['applications_closed_reason', 'reopen_count', 'moderation']);
});

it('answers 404 to a not-selected applicant and a stranger on an assigned task', function () {
    [$task] = A::assigned(T::poster(0), A::worker());
    $loser = A::worker();
    A::application($task, $loser, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    showTaskAs($loser, $task)->assertNotFound();
    showTaskAs(A::worker(), $task)->assertNotFound();
});

it('shows a released worker the reopened task without the pin, a worker block or a role, and their released application', function () {
    $worker = A::worker();
    $task = A::lockedTask(T::poster(0), 300, ['reopen_count' => 1]);
    $application = A::application($task, $worker, ['status' => ApplicationStatus::Released, 'decided_at' => now()]);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $worker->id]);

    $response = showTaskAs($worker, $task)->assertOk();

    $data = $response->json('data');
    expect($data['worker'])->toBeNull()
        ->and($data['my_role'])->toBeNull()
        ->and($data['my_application'])->toEqual(['ulid' => $application->ulid, 'status' => 'released'])
        ->and($data)->not->toHaveKey('location');
    T::assertNoExactPin($response);
});
