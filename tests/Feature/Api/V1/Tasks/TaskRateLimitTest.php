<?php

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use App\Models\Task;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.store', 'tasks.cancel', 'tasks.quote'));

it('allows 20 task posts and cancels per user per hour, refused and blocked posts included, then answers 429', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block]);
    $poster = T::poster(5000);
    $statuses = [];

    foreach (range(1, 8) as $i) {
        $statuses[] = T::post($poster, T::payload(['title' => 'A forbiddenword task']))->getStatusCode();
    }
    foreach (range(1, 4) as $i) {
        $statuses[] = T::post($poster, T::payload(['points' => 1001]))->getStatusCode();
    }
    $ulids = [];
    foreach (range(1, 4) as $i) {
        $response = T::post($poster, T::payload(['points' => 50]));
        $statuses[] = $response->getStatusCode();
        $ulids[] = $response->json('data.ulid');
    }
    foreach ($ulids as $ulid) {
        $statuses[] = T::cancel($poster, $ulid)->getStatusCode();
    }

    expect($statuses)->toBe([...array_fill(0, 8, 422), ...array_fill(0, 4, 422), ...array_fill(0, 4, 201), ...array_fill(0, 4, 200)]);

    AuthFixtures::assertThrottled(T::post($poster, T::payload(['points' => 50])));
    AuthFixtures::assertThrottled(T::cancel($poster, $ulids[0]));
    expect(Task::query()->where('poster_id', $poster->id)->count())->toBe(4);

    T::post(T::poster(1000), T::payload(['points' => 50]))->assertCreated();
});

it('allows 60 quotes per user per minute, then answers 429', function () {
    $user = T::poster(0);

    foreach (range(1, 60) as $i) {
        expect(T::get($user, '/api/v1/tasks/quote', ['points' => 300])->getStatusCode())->toBe(200);
    }

    AuthFixtures::assertThrottled(T::get($user, '/api/v1/tasks/quote', ['points' => 300]));
    T::get(T::poster(0), '/api/v1/tasks/quote', ['points' => 300])->assertOk();
});
