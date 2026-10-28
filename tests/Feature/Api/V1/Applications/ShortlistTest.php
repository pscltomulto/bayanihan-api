<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Task;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * @return array{0: Task, 1: list<Application>}
 */
function shortlistWorld(int $applicants = 7): array
{
    $task = A::task(T::poster(0));
    $applications = array_map(fn (array $pair) => $pair[1], A::pendingApplicants($task, $applicants));

    return [$task, $applications];
}

it('stars a pending application and returns the ulid, the star, the count and the maximum', function () {
    [$task, [$application]] = shortlistWorld(2);

    $response = A::shortlist($task->poster, $application)->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(A::SHORTLIST_KEYS)
        ->and($response->json('data'))->toEqual(['ulid' => $application->ulid, 'shortlisted' => true, 'shortlist_count' => 1, 'max_shortlist' => 5])
        ->and($application->fresh()->shortlisted)->toBeTrue()
        ->and($task->fresh()->shortlist_count)->toBe(1);
    A::assertInvariants($task);
});

it('removes the star with shortlisted false and lowers the count', function () {
    [$task, [$application]] = shortlistWorld(2);
    A::shortlist($task->poster, $application)->assertOk();

    $response = A::shortlist($task->poster, $application, false)->assertOk();

    expect($response->json('data.shortlisted'))->toBeFalse()
        ->and($response->json('data.shortlist_count'))->toBe(0)
        ->and($application->fresh()->shortlisted)->toBeFalse();
    A::assertInvariants($task);
});

it('is idempotent: sending the same value twice leaves the star and the count as they are (:dataset)', function (bool $value) {
    [$task, [$application]] = shortlistWorld(2);
    A::shortlist($task->poster, $application, true)->assertOk();

    A::shortlist($task->poster, $application, $value)->assertOk();
    $again = A::shortlist($task->poster, $application, $value)->assertOk();

    expect($again->json('data.shortlisted'))->toBe($value)
        ->and($again->json('data.shortlist_count'))->toBe($value ? 1 : 0);
    A::assertInvariants($task);
})->with([true, false]);

it('allows 5 stars and refuses the 6th with 409 LIMIT_REACHED max_shortlist', function () {
    [$task, $applications] = shortlistWorld();
    foreach (array_slice($applications, 0, 5) as $application) {
        A::shortlist($task->poster, $application)->assertOk();
    }

    $response = A::shortlist($task->poster, $applications[5]);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toBe(['limit' => 'max_shortlist', 'max' => 5])
        ->and($applications[5]->fresh()->shortlisted)->toBeFalse()
        ->and($task->fresh()->shortlist_count)->toBe(5);
});

it('lets the poster star again after removing a star at the limit, and keeps a starred one starred at the limit', function () {
    [$task, $applications] = shortlistWorld();
    foreach (array_slice($applications, 0, 5) as $application) {
        A::shortlist($task->poster, $application)->assertOk();
    }

    A::shortlist($task->poster, $applications[0], true)->assertOk();
    A::shortlist($task->poster, $applications[0], false)->assertOk();
    A::shortlist($task->poster, $applications[5])->assertOk();

    expect($task->fresh()->shortlist_count)->toBe(5);
    A::assertInvariants($task);
});

it('follows the max_shortlist setting', function () {
    A::setLimit('max_shortlist', 1);
    [$task, $applications] = shortlistWorld(2);
    A::shortlist($task->poster, $applications[0])->assertOk();

    $response = A::shortlist($task->poster, $applications[1]);

    expect($response->json('errors'))->toBe(['limit' => 'max_shortlist', 'max' => 1]);
});

it('stars only pending applications: a withdrawn, expired or not selected one gets 409 APPLICATION_NOT_PENDING (:dataset)', function (ApplicationStatus $status) {
    $task = A::task(T::poster(0));
    $application = A::application($task, A::worker(), ['status' => $status, 'decided_at' => now()]);

    $response = A::shortlist($task->poster, $application);

    assertErrorShape($response, 409, 'APPLICATION_NOT_PENDING');
    expect($response->json('errors'))->toBe(['status' => $status->value]);
})->with([ApplicationStatus::Withdrawn, ApplicationStatus::Expired, ApplicationStatus::NotSelected]);

it('refuses a star once the task is assigned with 409 INVALID_TRANSITION', function () {
    [$task, $accepted] = A::assigned(T::poster(0), A::worker());
    $other = A::application($task, A::worker(), ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    $response = A::shortlist($task->poster, $other);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => 'assigned']);
    assertErrorShape(A::shortlist($task->poster, $accepted), 409, 'INVALID_TRANSITION');
});

it('still stars a pending application after the poster closed applications', function () {
    [$task, [$application]] = shortlistWorld(1);
    A::close($task->poster, $task)->assertOk();

    A::shortlist($task->poster, $application)->assertOk();
});

it('refuses a missing or non-boolean shortlisted with 422 (:dataset)', function (mixed $value) {
    [$task, [$application]] = shortlistWorld(1);

    $response = A::call($task->poster, 'POST', "/api/v1/applications/{$application->ulid}/shortlist", $value === 'missing' ? [] : ['shortlisted' => $value]);

    AuthFixtures::assertValidationError($response, 'shortlisted');
})->with(['missing' => 'missing', 'text' => 'maybe', 'array' => [[true]]]);

it('refuses the applicant with 403, a stranger with 404 and a suspended poster with 403 ACCOUNT_SUSPENDED', function () {
    [$task, [$application]] = shortlistWorld(1);
    $worker = $application->worker;

    A::shortlist($worker, $application)->assertForbidden();
    assertErrorShape(A::shortlist(A::worker(), $application), 404, 'NOT_FOUND');
    $task->poster->forceFill(['status' => UserStatus::Suspended])->save();
    assertErrorShape(A::shortlist($task->poster, $application), 403, 'ACCOUNT_SUSPENDED');
    expect($application->fresh()->shortlisted)->toBeFalse();
});

it('answers 404 for an unknown application and 401 without a token', function () {
    [$task] = shortlistWorld(1);

    A::shortlist($task->poster, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    A::guest()->postJson('/api/v1/applications/01JBF6Q2M8R4T6V8X0Z2B4D6F8/shortlist', ['shortlisted' => true])->assertUnauthorized();
});

it('never shows the star to the applicant, changes no standing and moves no points', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 1);
    $before = W::state();

    A::shortlist($task->poster, $application)->assertOk();

    expect(A::show($worker, $application)->assertOk()->getContent())->not->toContain('shortlisted')
        ->and(A::standing($worker))->toBe(100)
        ->and(A::standing($task->poster))->toBe(100)
        ->and(W::state())->toBe($before)
        ->and($task->fresh()->status)->toBe(TaskStatus::Open);
});
