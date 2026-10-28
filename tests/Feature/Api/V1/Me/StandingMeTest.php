<?php

use App\Enums\StandingReason;
use App\Models\User;
use App\Services\StandingService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('me.show', 'users.show', 'tasks.show', 'tasks.index'));

function meOf(User $user)
{
    return T::get($user, '/api/v1/me')->assertOk();
}

it('returns exactly the stats keys with standing as an integer', function () {
    $user = A::worker();

    $stats = meOf($user)->json('data.stats');

    expect(array_keys($stats))->toEqualCanonicalizing(AuthFixtures::ME_STATS_KEYS)
        ->and($stats['standing'])->toBeInt();
});

it('shows a new user a standing of 100', function () {
    expect(meOf(A::worker())->json('data.stats.standing'))->toBe(100);
});

it('shows 70 after three penalties', function () {
    $user = A::worker();

    foreach (range(1, 3) as $i) {
        DB::transaction(fn () => app(StandingService::class)->penalise($user->id, StandingReason::WorkerDropout));
    }

    expect(meOf($user)->json('data.stats.standing'))->toBe(70);
});

it('shows 0 for a user at the floor and 100 for one at the cap', function (int $standing) {
    $user = A::worker(standing: $standing);

    expect(meOf($user)->json('data.stats.standing'))->toBe($standing);
})->with([0, 100]);

it('keeps the other me keys unchanged', function () {
    $user = A::worker();

    expect(array_keys(meOf($user)->json('data')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS);
});

it('shows each user only their own standing', function () {
    $low = A::worker(standing: 40);
    $high = A::worker(standing: 90);

    expect(meOf($low)->json('data.stats.standing'))->toBe(40)
        ->and(meOf($high)->json('data.stats.standing'))->toBe(90);
});

it('puts no standing or band in the public profile of a user with a low standing', function () {
    $user = A::worker(standing: 40);

    $response = T::get(T::viewer(), "/api/v1/users/{$user->ulid}")->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::PUBLIC_USER_KEYS);
    A::assertNoKeys($response->json(), ['standing', 'standing_band']);
});

it('puts no standing or band in the poster block of the task detail or in a feed card', function () {
    $poster = A::worker(standing: 40);
    $task = A::task($poster);
    $viewer = T::viewer();

    $detail = T::get($viewer, "/api/v1/tasks/{$task->ulid}")->assertOk();
    $feed = T::get($viewer, '/api/v1/tasks')->assertOk();

    expect(array_keys($detail->json('data.poster')))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and(array_keys($feed->json('data.0.poster')))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS);
    A::assertNoKeys($detail->json(), ['standing', 'standing_band']);
    A::assertNoKeys($feed->json(), ['standing', 'standing_band']);
});

it('puts no band value into any body but the own me, whatever the standing', function () {
    $poster = A::worker(standing: 40);
    $task = A::task($poster);

    foreach ([T::get(T::viewer(), "/api/v1/tasks/{$task->ulid}"), T::get(T::viewer(), "/api/v1/users/{$poster->ulid}"), T::get(T::viewer(), '/api/v1/tasks')] as $response) {
        expect((string) $response->getContent())->not->toContain('standing');
    }
});
