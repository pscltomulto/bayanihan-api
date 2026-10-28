<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

function openTask(array $attributes = []): Task
{
    return A::task(T::poster(0), $attributes);
}

it('refuses a tier 0 user with 403 TIER_TOO_LOW', function () {
    $task = openTask();

    assertErrorShape(A::apply(A::worker(0), $task), 403, 'TIER_TOO_LOW');
    expect(Application::query()->count())->toBe(0);
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    $worker = A::worker();
    $worker->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(A::apply($worker, openTask()), 403, 'ACCOUNT_SUSPENDED');
    expect(Application::query()->count())->toBe(0);
});

it('refuses the poster of the task with 403 FORBIDDEN', function () {
    $poster = T::poster(0);
    $task = A::task($poster);

    assertErrorShape(A::apply($poster, $task), 403, 'FORBIDDEN');
    expect(Application::query()->count())->toBe(0);
});

it('answers 404 for a task that is held, hidden, cancelled or deleted (:dataset)', function (Closure $make) {
    $task = $make();

    assertErrorShape(A::apply(A::worker(), $task), 404, 'NOT_FOUND');
    expect(Application::query()->count())->toBe(0);
})->with([
    'held' => [fn () => openTask(['moderation' => TaskModeration::Held])],
    'hidden' => [fn () => openTask(['moderation' => TaskModeration::Hidden])],
    'cancelled' => [fn () => openTask(['status' => TaskStatus::Cancelled])],
    'deleted' => [function () {
        $task = openTask();
        $task->delete();

        return $task;
    }],
]);

it('answers 404 for an unknown task and for a malformed ulid', function () {
    $worker = A::worker();

    assertErrorShape(A::apply($worker, '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
    A::apply($worker, 'not-a-ulid')->assertNotFound();
});

it('answers 404 to a stranger for an assigned task', function () {
    [$task] = A::assigned(T::poster(0), A::worker());

    assertErrorShape(A::apply(A::worker(), $task), 404, 'NOT_FOUND');
});

it('refuses a worker who dropped out of the task with 403 RELEASED_FROM_TASK before any other check', function () {
    $task = openTask();
    $worker = A::worker();
    A::application($task, $worker, ['status' => ApplicationStatus::Released, 'decided_at' => now()]);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $worker->id]);

    assertErrorShape(A::apply($worker, $task), 403, 'RELEASED_FROM_TASK');
});

it('answers 409 ALREADY_APPLIED with the application ulid on a second apply', function () {
    $task = openTask();
    $worker = A::worker();
    $first = A::apply($worker, $task)->assertCreated()->json('data.ulid');

    $second = A::apply($worker, $task);

    assertErrorShape($second, 409, 'ALREADY_APPLIED');
    expect($second->json('errors'))->toBe(['application' => $first])
        ->and($task->fresh()->applicant_count)->toBe(1)
        ->and(Application::query()->count())->toBe(1);
});

it('does not let a worker apply again after withdrawing, once per task', function () {
    $task = openTask();
    $worker = A::worker();
    $withdrawn = A::application($task, $worker, ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    $response = A::apply($worker, $task);

    assertErrorShape($response, 409, 'ALREADY_APPLIED');
    expect($response->json('errors.application'))->toBe($withdrawn->ulid);
});

it('answers 409 APPLICATIONS_CLOSED with the reason when applications are closed (:dataset)', function (ApplicationsClosedReason $reason) {
    $task = openTask(['applications_open' => false, 'applications_closed_reason' => $reason]);

    $response = A::apply(A::worker(), $task);

    assertErrorShape($response, 409, 'APPLICATIONS_CLOSED');
    expect($response->json('errors'))->toBe(['reason' => $reason->value])
        ->and(Application::query()->count())->toBe(0);
})->with([ApplicationsClosedReason::PosterClosed, ApplicationsClosedReason::Full]);

it('answers 409 DEADLINE_PASSED when the task deadline has passed', function () {
    $task = openTask(['deadline_at' => now()->subMinute()]);

    assertErrorShape(A::apply(A::worker(), $task), 409, 'DEADLINE_PASSED');
    expect(Application::query()->count())->toBe(0);
});

// --- earliest_start_at --------------------------------------------------------------------

it('refuses a start time at or after the deadline with 422 on earliest_start_at (:dataset)', function (int $minutesFromDeadline) {
    $task = openTask(['deadline_at' => now()->addDays(2)]);

    $response = A::apply(A::worker(), $task, ['earliest_start_at' => $task->deadline_at->copy()->addMinutes($minutesFromDeadline)->utc()->toIso8601ZuluString()]);

    AuthFixtures::assertValidationError($response, 'earliest_start_at');
    expect(Application::query()->count())->toBe(0);
})->with(['at the deadline' => 0, 'after the deadline' => 90]);

it('accepts a start time just before the deadline', function () {
    $task = openTask(['deadline_at' => now()->addDays(2)]);

    A::apply(A::worker(), $task, ['earliest_start_at' => $task->deadline_at->copy()->subMinutes(5)->utc()->toIso8601ZuluString()])->assertCreated();
});

it('refuses a start time before today in Manila with 422', function () {
    $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'Asia/Manila'));
    $task = openTask(['deadline_at' => now()->addDays(3)]);

    $response = A::apply(A::worker(), $task, ['earliest_start_at' => Carbon::parse('2026-10-27 23:59:00', 'Asia/Manila')->utc()->toIso8601ZuluString()]);

    AuthFixtures::assertValidationError($response, 'earliest_start_at');
});

it('stores an earlier start time of today in Manila as now (:dataset)', function (string $manilaTime) {
    $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'Asia/Manila'));
    $task = openTask(['deadline_at' => now()->addDays(3)]);
    $worker = A::worker();

    A::apply($worker, $task, ['earliest_start_at' => Carbon::parse($manilaTime, 'Asia/Manila')->utc()->toIso8601ZuluString()])->assertCreated();

    $stored = Application::query()->where('worker_id', $worker->id)->firstOrFail()->earliest_start_at;
    expect(abs($stored->diffInSeconds(now())))->toBeLessThanOrEqual(5);
})->with(['10 minutes ago' => '2026-10-28 09:50:00', 'start of today' => '2026-10-28 00:00:00']);

it('keeps a future start time as sent', function () {
    $task = openTask(['deadline_at' => now()->addDays(3)]);
    $worker = A::worker();
    $start = now()->addDay()->startOfSecond();

    $response = A::apply($worker, $task, ['earliest_start_at' => $start->utc()->toIso8601ZuluString()])->assertCreated();

    expect($response->json('data.earliest_start_at'))->toBe($start->utc()->toIso8601ZuluString());
});

it('refuses a bad earliest_start_at with 422 (:dataset)', function (mixed $value) {
    $response = A::apply(A::worker(), openTask(), ['earliest_start_at' => $value]);

    AuthFixtures::assertValidationError($response, 'earliest_start_at');
})->with([
    'a date without a time zone' => '2026-10-29T09:00:00',
    'garbage' => 'tomorrow morning',
    'an array' => [['2026-10-29T09:00:00Z']],
    'an empty string' => '',
]);

it('refuses a body without earliest_start_at with 422', function () {
    AuthFixtures::assertValidationError(A::apply(A::worker(), openTask(), [], defaults: false), 'earliest_start_at');
});

// --- note and location --------------------------------------------------------------------

it('refuses a note over 300 characters with 422 and accepts exactly 300', function () {
    $task = openTask();

    AuthFixtures::assertValidationError(A::apply(A::worker(), $task, ['note' => str_repeat('a', 301)]), 'note');
    A::apply(A::worker(), $task, ['note' => str_repeat('a', 300)])->assertCreated();
});

it('refuses invisible format characters in the note with 422 (:dataset)', function (string $char) {
    $response = A::apply(A::worker(), openTask(), ['note' => 'Kaya ko po '.$char.'ito.']);

    AuthFixtures::assertValidationError($response, 'note');
    expect(Application::query()->count())->toBe(0);
})->with([
    'zero-width space' => "\u{200B}",
    'right-to-left override' => "\u{202E}",
    'word joiner' => "\u{2060}",
    'Hangul filler' => "\u{3164}",
]);

it('refuses a note that is not valid UTF-8 with 422', function () {
    AuthFixtures::assertValidationError(A::apply(A::worker(), openTask(), ['note' => "Kaya ko \xC3\x28 po"]), 'note');
});

it('refuses a note that is not text with 422', function () {
    AuthFixtures::assertValidationError(A::apply(A::worker(), openTask(), ['note' => ['a']]), 'note');
});

it('refuses lat without lng and lng without lat with 422 (:dataset)', function (array $body, string $field) {
    AuthFixtures::assertValidationError(A::apply(A::worker(), openTask(), $body), $field);
})->with([
    'lat alone' => [['lat' => 9.3068], 'lng'],
    'lng alone' => [['lng' => 123.3054], 'lat'],
]);

it('refuses a location outside the service area or out of range with 422 on lat (:dataset)', function (float $lat, float $lng) {
    AuthFixtures::assertValidationError(A::apply(A::worker(), openTask(), ['lat' => $lat, 'lng' => $lng]), 'lat');
})->with([
    'the equator' => [0.0, 0.0],
    'near the pole' => [89.9, 123.3],
    'past the antimeridian' => [9.3, 179.9],
    'latitude out of range' => [91.0, 123.3],
]);

// --- moderation ---------------------------------------------------------------------------

it('refuses a note with a block word with 422 CONTENT_BLOCKED on note, and stores no row or file', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => 'block']);
    $task = openTask();

    $response = A::apply(A::worker(), $task, ['note' => 'A forbiddenword note']);

    A::assertBlocked($response, 'note');
    expect($response->getContent())->not->toContain('forbiddenword')
        ->and(Application::query()->count())->toBe(0)
        ->and($task->fresh()->applicant_count)->toBe(0)
        ->and(Storage::disk('applications')->allFiles())->toBe([])
        ->and(A::noticeCount())->toBe(0);
});

it('lets a note with a review word through, since applications have no held state', function () {
    ModerationWord::factory()->create(['word' => 'maybeword', 'action' => 'review']);

    A::apply(A::worker(), openTask(), ['note' => 'A maybeword note'])->assertCreated();
});

// --- the cap ------------------------------------------------------------------------------

it('closes applications as full on the 15th applicant, notifies the poster, and refuses the 16th with reason full', function () {
    $task = openTask();

    foreach (range(1, 14) as $i) {
        A::apply(A::worker(), $task)->assertCreated();
    }
    expect($task->fresh()->applications_open)->toBeTrue()
        ->and(A::noticeCount($task->poster_id, 'applications_full'))->toBe(0);

    A::apply(A::worker(), $task)->assertCreated();

    $fresh = $task->fresh();
    expect($fresh->applicant_count)->toBe(15)
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::Full)
        ->and(A::noticeCount($task->poster_id, 'applications_full'))->toBe(1)
        ->and(A::noticeCount($task->poster_id, 'new_applicant'))->toBe(15);

    $sixteenth = A::apply(A::worker(), $task);
    assertErrorShape($sixteenth, 409, 'APPLICATIONS_CLOSED');
    expect($sixteenth->json('errors'))->toBe(['reason' => 'full'])
        ->and(Application::query()->where('task_id', $task->id)->count())->toBe(15);
    A::assertInvariants($task);
});

it('uses the limits setting for the cap', function () {
    A::setLimit('max_applicants', 2);
    $task = openTask();

    A::apply(A::worker(), $task)->assertCreated();
    A::apply(A::worker(), $task)->assertCreated();

    expect($task->fresh()->applications_closed_reason)->toBe(ApplicationsClosedReason::Full);
    assertErrorShape(A::apply(A::worker(), $task), 409, 'APPLICATIONS_CLOSED');
});

it('counts only pending applications against the cap', function () {
    A::setLimit('max_applicants', 2);
    $task = openTask();
    A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);
    A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);
    A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    A::apply(A::worker(), $task)->assertCreated();

    expect($task->fresh()->applications_open)->toBeTrue()
        ->and($task->fresh()->applicant_count)->toBe(1);
});

it('does not send applications_full for a task that stays below the cap', function () {
    $task = openTask();

    A::apply(A::worker(), $task)->assertCreated();

    expect(A::noticeCount($task->poster_id, 'applications_full'))->toBe(0);
});

it('rolls back the application, the counters and the notices when the insert fails', function () {
    $task = openTask();
    DB::beforeExecuting(function (string $sql) {
        if (str_contains(strtolower($sql), 'insert into `applications`')) {
            throw new RuntimeException('simulated database failure');
        }
    });

    A::apply(A::worker(), $task)->assertStatus(500);

    expect(Application::query()->count())->toBe(0)
        ->and($task->fresh()->applicant_count)->toBe(0)
        ->and($task->fresh()->first_applicant_at)->toBeNull()
        ->and(A::noticeCount())->toBe(0);
});
