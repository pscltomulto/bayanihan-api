<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.index', 'tasks.show', 'tasks.cancel', 'tasks.quote', 'tasks.photos.store', 'me.tasks.index', 'me.jobs.index'));

/**
 * One open, one held, one assigned, one completed (pin hidden) and one cancelled task, all with the known pin.
 *
 * @return array{open: Task, held: Task, assigned: Task, completed: Task, cancelled: Task, poster: User}
 */
function sweepWorld(): array
{
    $poster = T::poster(0);
    $worker = T::viewer();

    return [
        'poster' => $poster,
        'open' => T::task($poster),
        'held' => T::task($poster, ['moderation' => TaskModeration::Held]),
        'assigned' => T::assignedTask($poster, $worker),
        'completed' => T::assignedTask($poster, $worker, TaskStatus::Completed, ['hidden_at' => now()->subDay()]),
        'cancelled' => T::task($poster, ['status' => TaskStatus::Cancelled]),
    ];
}

/**
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
 */
function sweepRequests(array $world): array
{
    return [
        'feed' => ['GET', '/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 10]],
        'feed newest' => ['GET', '/api/v1/tasks', ['sort' => 'newest']],
        'show open' => ['GET', "/api/v1/tasks/{$world['open']->ulid}", []],
        'show held' => ['GET', "/api/v1/tasks/{$world['held']->ulid}", []],
        'show assigned' => ['GET', "/api/v1/tasks/{$world['assigned']->ulid}", []],
        'show completed' => ['GET', "/api/v1/tasks/{$world['completed']->ulid}", []],
        'show cancelled' => ['GET', "/api/v1/tasks/{$world['cancelled']->ulid}", []],
        'show with distance' => ['GET', "/api/v1/tasks/{$world['open']->ulid}", ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG]],
        'cancel open' => ['POST', "/api/v1/tasks/{$world['open']->ulid}/cancel", []],
        'cancel held' => ['POST', "/api/v1/tasks/{$world['held']->ulid}/cancel", []],
        'photo open' => ['POST', "/api/v1/tasks/{$world['open']->ulid}/photos", ['photo' => ImageFixtures::fakeJpeg(60, 40)]],
        'quote' => ['GET', '/api/v1/tasks/quote', ['points' => 300]],
        'my tasks' => ['GET', '/api/v1/me/tasks', []],
        'my jobs' => ['GET', '/api/v1/me/jobs', []],
        'validation error' => ['GET', '/api/v1/tasks', ['radius_km' => 2]],
    ];
}

function sweep(User $viewer, array $world): void
{
    foreach (sweepRequests($world) as $name => [$method, $uri, $params]) {
        app('auth')->forgetGuards();
        $request = test()->withToken(AuthFixtures::token($viewer));
        $response = match (true) {
            $method === 'GET' => $request->getJson($uri.($params === [] ? '' : '?'.http_build_query($params))),
            default => $request->post($uri, $params, ['Accept' => 'application/json']),
        };

        expect($response->getStatusCode())->not->toBe(500, "{$name} crashed");
        try {
            T::assertNoExactPin($response);
        } catch (Throwable $e) {
            throw new RuntimeException("Endpoint [{$name}] leaked: ".$e->getMessage(), 0, $e);
        }
    }
}

it('never leaks the exact pin, landmark, address or create_key to a stranger on any endpoint', function () {
    $world = sweepWorld();

    sweep(T::viewer(), $world);
});

it('never leaks them to a tier 0 user on any endpoint', function () {
    $world = sweepWorld();

    sweep(T::poster(0, tier: 0), $world);
});

it('never leaks them to a user with a pending application on any endpoint', function () {
    $world = sweepWorld();
    $applicant = T::viewer();
    Application::factory()->create(['task_id' => $world['open']->id, 'worker_id' => $applicant->id]);

    sweep($applicant, $world);
});

it('does not let the exact pin of any task of a poster appear in that poster\'s own lists', function () {
    $world = sweepWorld();

    T::assertNoExactPin(T::get($world['poster'], '/api/v1/me/tasks'));
    T::assertNoExactPin(T::get($world['poster'], '/api/v1/tasks', ['sort' => 'newest']));
});
