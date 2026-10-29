<?php

use App\Enums\ApplicationStatus;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

/*
| Fix round 1 (security L5, code LOW-3): a soft-deleted task or user behind an
| application gives a 404 or a null block, never a 500.
*/

beforeEach(fn () => A::boot());

it('answers 404, not 500, for an application whose task was deleted (:dataset)', function (string $endpoint) {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);
    $poster = $task->poster;
    $task->delete();

    foreach ([$worker, $poster] as $viewer) {
        $response = match ($endpoint) {
            'show' => A::show($viewer, $application),
            'messages' => A::messages($viewer, $application),
            'message' => A::message($viewer, $application, 'Hello po'),
            'withdraw' => A::withdrawApplication($viewer, $application),
            'shortlist' => A::shortlist($viewer, $application),
            'accept' => A::accept($viewer, $application),
        };

        assertErrorShape($response, 404, 'NOT_FOUND');
    }
})->with(['show', 'messages', 'message', 'withdraw', 'shortlist', 'accept']);

it('leaves an application of a deleted task out of my applications', function () {
    $worker = A::worker();
    $gone = A::task(T::poster(0));
    A::application($gone, $worker);
    $kept = A::application(A::task(T::poster(0)), $worker);
    $gone->delete();

    expect(A::ulids(A::mine($worker)))->toBe([$kept->ulid]);
});

it('leaves a deleted worker out of the applicant list', function () {
    $task = A::task(T::poster(0));
    $gone = A::worker();
    A::application($task, $gone);
    $kept = A::application($task, A::worker());
    $gone->delete();

    expect(A::ulids(A::applicants($task->poster, $task)))->toBe([$kept->ulid]);
});

it('shows the poster an application of a deleted worker with a null worker block', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);
    $worker->delete();

    expect(A::show($task->poster, $application)->assertOk()->json('data.worker'))->toBeNull();
});

it('lets a worker withdraw and drop out when the poster account was deleted', function () {
    $poster = T::poster(1000);
    $open = A::task($poster);
    $applicant = A::worker();
    $application = A::application($open, $applicant);
    $picked = A::worker();
    [$assigned] = A::assigned($poster, $picked, [], 1);
    $poster->delete();

    A::withdrawApplication($applicant, $application)->assertNoContent();
    A::dropout($picked, $assigned)->assertOk();

    expect($application->fresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($assigned->fresh()->worker_id)->toBeNull();
});
