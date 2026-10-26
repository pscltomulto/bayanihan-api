<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.show'));

function viewAs(User $viewer, Task $task)
{
    return T::get($viewer, "/api/v1/tasks/{$task->ulid}");
}

function expectPinVisible($response): void
{
    $location = $response->assertOk()->json('data.location');

    expect($location['lat'])->toEqualWithDelta(T::PIN_LAT, 0.000001)
        ->and($location['lng'])->toEqualWithDelta(T::PIN_LNG, 0.000001)
        ->and($location['landmark'])->toBe(T::LANDMARK)
        ->and($location['address_text'])->toBe(T::ADDRESS);
}

function expectPinHidden($response): void
{
    $response->assertOk();

    expect($response->json('data'))->not->toHaveKey('location');
    T::assertNoExactPin($response);
}

it('gives the poster the exact pin', function () {
    $poster = T::poster(0);

    expectPinVisible(viewAs($poster, T::task($poster)));
});

it('gives the accepted worker the pin while hidden_at is null or in the future', function (?string $hiddenAt) {
    $worker = T::viewer();
    $task = T::assignedTask(T::poster(0), $worker, TaskStatus::InProgress, ['hidden_at' => $hiddenAt === null ? null : now()->modify($hiddenAt)]);

    expectPinVisible(viewAs($worker, $task));
})->with(['null' => [null], 'in an hour' => ['+1 hour'], 'in a week' => ['+7 days']]);

it('takes the exact pin from the accepted worker once hidden_at has passed', function () {
    $worker = T::viewer();
    $task = T::assignedTask(T::poster(0), $worker, TaskStatus::Completed, ['hidden_at' => now()->subSecond()]);

    expectPinHidden(viewAs($worker, $task));
});

it('stops showing the pin to the worker exactly when hidden_at passes', function () {
    $worker = T::viewer();
    $task = T::assignedTask(T::poster(0), $worker, TaskStatus::Completed, ['hidden_at' => now()->addMinutes(5)]);
    expectPinVisible(viewAs($worker, $task));

    $this->travel(6)->minutes();

    expectPinHidden(viewAs($worker, $task));
});

it('never gives the exact pin to a stranger on an open task', function () {
    expectPinHidden(viewAs(T::viewer(), T::task(T::poster(0))));
});

it('never gives the exact pin to a tier 0 user', function () {
    expectPinHidden(viewAs(T::poster(0, tier: 0), T::task(T::poster(0))));
});

it('never gives the exact pin to a user with a pending application', function () {
    $applicant = T::viewer();
    $task = T::task(T::poster(0));
    Application::factory()->create(['task_id' => $task->id, 'worker_id' => $applicant->id]);

    expectPinHidden(viewAs($applicant, $task));
});

it('never gives the exact pin to a worker of another task', function () {
    $task = T::task(T::poster(0));
    $otherWorker = T::viewer();
    T::assignedTask(T::poster(0), $otherWorker);

    expectPinHidden(viewAs($otherWorker, $task));
});

it('never gives the exact pin to a user who was the worker of a different task of the same poster', function () {
    $poster = T::poster(0);
    $worker = T::viewer();
    T::assignedTask($poster, $worker);
    $open = T::task($poster);

    expectPinHidden(viewAs($worker, $open));
});

it('keeps the pin out of every error body for a viewer without access', function (array $attributes) {
    $task = T::task(T::poster(0), $attributes);

    $response = viewAs(T::viewer(), $task);

    $response->assertNotFound();
    T::assertNoExactPin($response);
})->with([
    'held' => [['moderation' => TaskModeration::Held]],
    'cancelled' => [['status' => TaskStatus::Cancelled]],
]);

it('never gives a worker who is not on the task the pin of an assigned task (404)', function () {
    $task = T::assignedTask(T::poster(0), T::viewer());

    $response = viewAs(T::viewer(), $task);

    $response->assertNotFound();
    T::assertNoExactPin($response);
});
