<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\User;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('me.tasks.index', 'me.jobs.index'));

/**
 * @param  array<string, mixed>  $query
 */
function myTasks(User $user, array $query = [])
{
    return T::get($user, '/api/v1/me/tasks', $query);
}

/**
 * @param  array<string, mixed>  $query
 */
function myJobs(User $user, array $query = [])
{
    return T::get($user, '/api/v1/me/jobs', $query);
}

/**
 * @return list<string>
 */
function ulidsOf($response): array
{
    return array_column($response->assertOk()->json('data'), 'ulid');
}

// --- /me/tasks ------------------------------------------------------------------

it('lists only my tasks, newest first, with status and moderation on every card', function () {
    $me = T::poster(0);
    $old = T::task($me, ['created_at' => now()->subHours(2)]);
    $new = T::task($me, ['created_at' => now()->subMinutes(5)]);
    T::task(T::poster(0));

    $response = myTasks($me)->assertOk();

    expect(ulidsOf($response))->toBe([$new->ulid, $old->ulid]);
    T::assertItemKeys($response, [...T::CARD_KEYS, 'status', 'moderation']);
    expect($response->json('data.0.is_mine'))->toBeTrue()
        ->and($response->json('data.0.status'))->toBe('open')
        ->and($response->json('data.0.moderation'))->toBe('clean');
});

it('shows held, hidden and cancelled tasks to their poster with their state', function () {
    $me = T::poster(0);
    $held = T::task($me, ['moderation' => TaskModeration::Held, 'created_at' => now()->subMinutes(1)]);
    $hidden = T::task($me, ['moderation' => TaskModeration::Hidden, 'created_at' => now()->subMinutes(2)]);
    $cancelled = T::task($me, ['status' => TaskStatus::Cancelled, 'created_at' => now()->subMinutes(3)]);

    $cards = myTasks($me)->assertOk()->json('data');

    expect(array_column($cards, 'ulid'))->toBe([$held->ulid, $hidden->ulid, $cancelled->ulid])
        ->and(array_column($cards, 'moderation'))->toBe(['held', 'hidden', 'clean'])
        ->and(array_column($cards, 'status'))->toBe(['open', 'open', 'cancelled']);
});

it('never lists another user\'s tasks, nor my soft-deleted ones', function () {
    $me = T::poster(0);
    $mine = T::task($me);
    T::task($me)->delete();
    T::task(T::poster(0));
    T::assignedTask(T::poster(0), $me);

    expect(ulidsOf(myTasks($me)))->toBe([$mine->ulid]);
});

it('filters my tasks by status group (:dataset)', function (string $filter, array $expected) {
    $me = T::poster(0);
    $worker = T::viewer();
    $tasks = [
        'open' => T::task($me, ['created_at' => now()->subMinutes(1)]),
        'assigned' => T::task($me, ['status' => TaskStatus::Assigned, 'worker_id' => $worker->id, 'created_at' => now()->subMinutes(2)]),
        'in_progress' => T::task($me, ['status' => TaskStatus::InProgress, 'worker_id' => $worker->id, 'created_at' => now()->subMinutes(3)]),
        'proof_submitted' => T::task($me, ['status' => TaskStatus::ProofSubmitted, 'worker_id' => $worker->id, 'created_at' => now()->subMinutes(4)]),
        'disputed' => T::task($me, ['status' => TaskStatus::Disputed, 'worker_id' => $worker->id, 'created_at' => now()->subMinutes(5)]),
        'completed' => T::task($me, ['status' => TaskStatus::Completed, 'worker_id' => $worker->id, 'created_at' => now()->subMinutes(6)]),
        'cancelled' => T::task($me, ['status' => TaskStatus::Cancelled, 'created_at' => now()->subMinutes(7)]),
    ];

    expect(ulidsOf(myTasks($me, ['status' => $filter])))->toBe(array_map(fn (string $key) => $tasks[$key]->ulid, $expected));
})->with([
    'open' => ['open', ['open']],
    'active' => ['active', ['assigned', 'in_progress', 'proof_submitted', 'disputed']],
    'completed' => ['completed', ['completed']],
    'cancelled' => ['cancelled', ['cancelled']],
]);

it('pages my tasks with a cursor and no duplicates', function () {
    $me = T::poster(0);
    $expected = collect(range(1, 5))->map(fn (int $i) => T::task($me, ['created_at' => now()->subMinutes($i)])->ulid)->all();

    $first = myTasks($me, ['per_page' => 2])->assertOk();
    $second = myTasks($me, ['per_page' => 2, 'cursor' => $first->json('meta.next_cursor')])->assertOk();
    $third = myTasks($me, ['per_page' => 2, 'cursor' => $second->json('meta.next_cursor')])->assertOk();

    expect(array_merge(ulidsOf($first), ulidsOf($second), ulidsOf($third)))->toBe($expected)
        ->and($third->json('meta.next_cursor'))->toBeNull();
});

it('rejects a status outside the allowed set with 422 (:dataset)', function (string $status) {
    AuthFixtures::assertValidationError(myTasks(T::poster(0), ['status' => $status]), 'status');
})->with(['unknown' => 'bogus', 'raw status' => 'assigned', 'jobs-only word' => 'jobs']);

it('keeps the exact pin out of /me/tasks', function () {
    $me = T::poster(0);
    T::task($me);
    T::task($me, ['moderation' => TaskModeration::Held]);

    T::assertNoExactPin(myTasks($me)->assertOk());
});

// --- /me/jobs -------------------------------------------------------------------

it('lists the tasks where I am the accepted worker, newest first, with status and no moderation', function () {
    $me = T::viewer();
    $poster = T::poster(0);
    $first = T::assignedTask($poster, $me);
    $first->forceFill(['created_at' => now()->subHours(2)])->save();
    $second = T::assignedTask($poster, $me, TaskStatus::InProgress);

    $response = myJobs($me)->assertOk();

    expect(ulidsOf($response))->toBe([$second->ulid, $first->ulid]);
    T::assertItemKeys($response, [...T::CARD_KEYS, 'status']);
    expect($response->json('data.0.status'))->toBe('in_progress')
        ->and($response->json('data.0.is_mine'))->toBeFalse();
});

it('never lists a task I only applied to, nor tasks of other workers, nor tasks I posted', function () {
    $me = T::viewer();
    $poster = T::poster(0);
    $applied = T::task($poster);
    Application::factory()->create(['task_id' => $applied->id, 'worker_id' => $me->id]);
    T::assignedTask($poster, T::viewer());
    T::task($me);
    $mine = T::assignedTask($poster, $me);

    expect(ulidsOf(myJobs($me)))->toBe([$mine->ulid]);
});

it('filters my jobs by status group (:dataset)', function (string $filter, array $expected) {
    $me = T::viewer();
    $poster = T::poster(0);
    $jobs = [
        'assigned' => T::task($poster, ['status' => TaskStatus::Assigned, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(1)]),
        'in_progress' => T::task($poster, ['status' => TaskStatus::InProgress, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(2)]),
        'proof_submitted' => T::task($poster, ['status' => TaskStatus::ProofSubmitted, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(3)]),
        'disputed' => T::task($poster, ['status' => TaskStatus::Disputed, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(4)]),
        'completed' => T::task($poster, ['status' => TaskStatus::Completed, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(5)]),
        'cancelled' => T::task($poster, ['status' => TaskStatus::Cancelled, 'worker_id' => $me->id, 'created_at' => now()->subMinutes(6)]),
    ];

    expect(ulidsOf(myJobs($me, ['status' => $filter])))->toBe(array_map(fn (string $key) => $jobs[$key]->ulid, $expected));
})->with([
    'active' => ['active', ['assigned', 'in_progress', 'proof_submitted', 'disputed']],
    'completed' => ['completed', ['completed']],
    'cancelled' => ['cancelled', ['cancelled']],
]);

it('rejects a jobs status outside active, completed and cancelled with 422', function (string $status) {
    AuthFixtures::assertValidationError(myJobs(T::viewer(), ['status' => $status]), 'status');
})->with(['open' => 'open', 'unknown' => 'bogus']);

it('keeps the exact pin out of /me/jobs even for the accepted worker', function () {
    $me = T::viewer();
    T::assignedTask(T::poster(0), $me);

    T::assertNoExactPin(myJobs($me)->assertOk());
});

it('pages my jobs with a cursor and no duplicates', function () {
    $me = T::viewer();
    $poster = T::poster(0);
    $expected = collect(range(1, 3))->map(fn (int $i) => T::task($poster, ['status' => TaskStatus::Assigned, 'worker_id' => $me->id, 'created_at' => now()->subMinutes($i)])->ulid)->all();

    $first = myJobs($me, ['per_page' => 2])->assertOk();
    $second = myJobs($me, ['per_page' => 2, 'cursor' => $first->json('meta.next_cursor')])->assertOk();

    expect(array_merge(ulidsOf($first), ulidsOf($second)))->toBe($expected)
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('requires authentication on both lists', function (string $uri) {
    $this->getJson($uri)->assertUnauthorized();
})->with(['/api/v1/me/tasks', '/api/v1/me/jobs']);
