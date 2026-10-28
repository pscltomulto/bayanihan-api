<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\NotificationKind;
use App\Enums\StandingReason;
use App\Enums\TaskCancelReason;
use App\Exceptions\Domain\AlreadyApplied;
use App\Exceptions\Domain\ApplicationNotPending;
use App\Exceptions\Domain\ApplicationsClosed;
use App\Exceptions\Domain\DeadlinePassed;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\ReleasedFromTask;
use App\Exceptions\Domain\TaskUnderReview;
use App\Exceptions\Domain\WorkerUnavailable;
use Illuminate\Support\Facades\Route;

it('renders each Phase 5 domain exception in the API envelope with its status, code, errors and default message (:dataset)', function (Closure $make, int $status, string $code, array $errors, string $message) {
    Route::middleware('api')->get('api/v1/_test/phase5', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase5');

    assertErrorShape($response, $status, $code);
    expect($response->json('errors'))->toBe($errors)
        ->and($response->json('message'))->toBe($message);
})->with([
    'already applied' => [fn () => new AlreadyApplied('01JBG2A7K3M5N7P9Q1R3S5T7V9'), 409, 'ALREADY_APPLIED', ['application' => '01JBG2A7K3M5N7P9Q1R3S5T7V9'], 'You already applied to this task.'],
    'applications closed, full' => [fn () => new ApplicationsClosed(ApplicationsClosedReason::Full), 409, 'APPLICATIONS_CLOSED', ['reason' => 'full'], 'This task is no longer taking applications.'],
    'applications closed, poster closed' => [fn () => new ApplicationsClosed(ApplicationsClosedReason::PosterClosed), 409, 'APPLICATIONS_CLOSED', ['reason' => 'poster_closed'], 'This task is no longer taking applications.'],
    'applications closed, accepted' => [fn () => new ApplicationsClosed(ApplicationsClosedReason::Accepted), 409, 'APPLICATIONS_CLOSED', ['reason' => 'accepted'], 'This task is no longer taking applications.'],
    'application not pending' => [fn () => new ApplicationNotPending('withdrawn'), 409, 'APPLICATION_NOT_PENDING', ['status' => 'withdrawn'], 'This application is no longer pending.'],
    'released from task' => [fn () => new ReleasedFromTask, 403, 'RELEASED_FROM_TASK', [], "You can't apply again to a task you dropped out of."],
    'deadline passed' => [fn () => new DeadlinePassed, 409, 'DEADLINE_PASSED', [], 'The deadline for this task has passed.'],
    'worker unavailable' => [fn () => new WorkerUnavailable, 409, 'WORKER_UNAVAILABLE', [], "This worker can't take tasks right now."],
    'task under review' => [fn () => new TaskUnderReview, 409, 'TASK_UNDER_REVIEW', [], 'This task is under review.'],
]);

it('lets a message override the default of each exception that takes one', function (Closure $make) {
    expect($make()->getMessage())->toBe('Custom text.');
})->with([
    'already applied' => [fn () => new AlreadyApplied('01JBG2A7K3M5N7P9Q1R3S5T7V9', 'Custom text.')],
    'applications closed' => [fn () => new ApplicationsClosed(ApplicationsClosedReason::Full, 'Custom text.')],
    'application not pending' => [fn () => new ApplicationNotPending('expired', 'Custom text.')],
    'released from task' => [fn () => new ReleasedFromTask('Custom text.')],
    'deadline passed' => [fn () => new DeadlinePassed('Custom text.')],
    'worker unavailable' => [fn () => new WorkerUnavailable('Custom text.')],
    'task under review' => [fn () => new TaskUnderReview('Custom text.')],
]);

it('extends the domain exception base class', function (string $class) {
    expect(is_subclass_of($class, DomainException::class))->toBeTrue();
})->with([AlreadyApplied::class, ApplicationsClosed::class, ApplicationNotPending::class, ReleasedFromTask::class, DeadlinePassed::class, WorkerUnavailable::class, TaskUnderReview::class]);

it('has the new enum values', function () {
    expect(TaskCancelReason::from('worker_dropout'))->toBe(TaskCancelReason::WorkerDropout)
        ->and(NotificationKind::from('standing_lowered'))->toBe(NotificationKind::StandingLowered)
        ->and(StandingReason::from('poster_cancelled'))->toBe(StandingReason::PosterCancelled)
        ->and(StandingReason::from('worker_dropout'))->toBe(StandingReason::WorkerDropout)
        ->and(array_map(fn ($case) => $case->value, StandingReason::cases()))->toEqualCanonicalizing(['poster_cancelled', 'worker_dropout']);
});
