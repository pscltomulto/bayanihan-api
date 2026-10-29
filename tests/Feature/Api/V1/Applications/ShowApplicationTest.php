<?php

use App\Enums\ApplicationStatus;
use App\Enums\UserStatus;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

it('shows the applicant the MyApplication keys, with no distance, category_done, star or score', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker, ['note' => 'Kaya ko po.', 'shortlisted' => true, 'distance_m' => 600, 'category_done' => 3, 'match_score' => 87]);

    $response = A::show($worker, $application)->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(A::MY_APPLICATION_KEYS)
        ->and(array_keys($data['task']))->toEqualCanonicalizing(A::MY_APPLICATION_TASK_KEYS)
        ->and($data['ulid'])->toBe($application->ulid)
        ->and($data['status'])->toBe('pending')
        ->and($data['note'])->toBe('Kaya ko po.')
        ->and($data['max_questions'])->toBe(3);
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
    expect($response->getContent())->not->toContain('shortlisted')->not->toContain('distance')->not->toContain('category_done');
});

it('shows the poster the Applicant keys with the worker block', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker(stats: ['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58, 'tasks_done' => 21]);
    $application = A::application($task, $worker, ['shortlisted' => true, 'distance_m' => 600, 'category_done' => 3]);

    $response = A::show($task->poster, $application)->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(A::APPLICANT_KEYS)
        ->and(array_keys($data['worker']))->toEqualCanonicalizing(A::APPLICANT_WORKER_KEYS)
        ->and($data['worker']['ulid'])->toBe($worker->ulid)
        ->and($data['worker']['rating_avg'])->toBe('4.8')
        ->and($data['worker']['rating_count'])->toBe(12)
        ->and($data['worker']['tasks_done'])->toBe(21)
        ->and($data['shortlisted'])->toBeTrue()
        ->and($data['distance_band'])->toBe('under_1_km')
        ->and($data['category_done'])->toBe(3);
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
});

it('answers 404 to another applicant, a stranger and an unknown ulid, never 403 (:dataset)', function (string $who) {
    $task = A::task(T::poster(0));
    $application = A::application($task, A::worker());
    $other = A::worker();
    A::application($task, $other);
    $viewer = $who === 'other applicant' ? $other : A::worker();

    $response = A::show($viewer, $who === 'unknown' ? '01JBF6Q2M8R4T6V8X0Z2B4D6F8' : $application);

    assertErrorShape($response, 404, 'NOT_FOUND');
})->with(['other applicant', 'stranger', 'unknown']);

it('shows a withdrawn or released application to its worker and to the poster', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker, ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    expect(A::show($worker, $application)->assertOk()->json('data.status'))->toBe('withdrawn')
        ->and(A::show($task->poster, $application)->assertOk()->json('data.status'))->toBe('withdrawn');
});

it('lets a suspended user read an application and their application list', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);
    $worker->forceFill(['status' => UserStatus::Suspended])->save();

    A::show($worker, $application)->assertOk();
    A::mine($worker)->assertOk();
});

it('requires authentication', function () {
    $application = A::application(A::task(T::poster(0)), A::worker());

    A::guest()->getJson("/api/v1/applications/{$application->ulid}")->assertUnauthorized();
});

// --- GET /me/applications -----------------------------------------------------------------

it('lists my applications newest first in the MyApplication shape with next_cursor and per_page', function () {
    $worker = A::worker();
    $older = A::application(A::task(T::poster(0)), $worker, ['created_at' => now()->subDays(2)]);
    $newer = A::application(A::task(T::poster(0)), $worker, ['created_at' => now()->subDay()]);
    A::application(A::task(T::poster(0)), A::worker());

    $response = A::mine($worker)->assertOk();

    expect(array_column($response->json('data'), 'ulid'))->toBe([$newer->ulid, $older->ulid])
        ->and(array_keys($response->json()))->toEqualCanonicalizing(['data', 'meta'])
        ->and($response->json('meta'))->toEqual(['next_cursor' => null, 'per_page' => 20]);

    foreach ($response->json('data') as $item) {
        expect(array_keys($item))->toEqualCanonicalizing(A::MY_APPLICATION_KEYS);
    }
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
});

it('filters my applications by active (pending and accepted) or closed (the rest)', function () {
    $worker = A::worker();
    $statuses = [
        'pending' => ApplicationStatus::Pending, 'accepted' => ApplicationStatus::Accepted, 'not_selected' => ApplicationStatus::NotSelected,
        'withdrawn' => ApplicationStatus::Withdrawn, 'expired' => ApplicationStatus::Expired, 'released' => ApplicationStatus::Released,
    ];
    $made = [];

    foreach ($statuses as $name => $status) {
        $made[$name] = A::application(A::task(T::poster(0)), $worker, ['status' => $status])->ulid;
    }

    expect(A::ulids(A::mine($worker, ['status' => 'active'])))->toEqualCanonicalizing([$made['pending'], $made['accepted']])
        ->and(A::ulids(A::mine($worker, ['status' => 'closed'])))->toEqualCanonicalizing([$made['not_selected'], $made['withdrawn'], $made['expired'], $made['released']])
        ->and(A::ulids(A::mine($worker)))->toHaveCount(6);
});

it('pages my applications with a cursor and no gap or duplicate', function () {
    $worker = A::worker();
    $made = [];

    foreach (range(1, 5) as $i) {
        $made[] = A::application(A::task(T::poster(0)), $worker, ['created_at' => now()->subMinutes($i)])->ulid;
    }

    $first = A::mine($worker, ['per_page' => 2])->assertOk();
    $second = A::mine($worker, ['per_page' => 2, 'cursor' => $first->json('meta.next_cursor')])->assertOk();
    $third = A::mine($worker, ['per_page' => 2, 'cursor' => $second->json('meta.next_cursor')])->assertOk();

    expect(array_column($first->json('data'), 'ulid'))->toBe([$made[0], $made[1]])
        ->and(array_column($second->json('data'), 'ulid'))->toBe([$made[2], $made[3]])
        ->and(array_column($third->json('data'), 'ulid'))->toBe([$made[4]])
        ->and($third->json('meta.next_cursor'))->toBeNull()
        ->and($first->json('meta.per_page'))->toBe(2);
});

it('never repeats or drops applications created at the same instant across a page boundary', function () {
    $worker = A::worker();
    $at = now()->subHour();
    $made = collect(range(1, 5))->map(fn () => A::application(A::task(T::poster(0)), $worker, ['created_at' => $at])->ulid)->all();

    $pages = [];
    $cursor = null;
    do {
        $response = A::mine($worker, ['per_page' => 2] + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
        $pages[] = array_column($response->json('data'), 'ulid');
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && count($pages) < 10);

    expect(array_map('count', $pages))->toBe([2, 2, 1])
        ->and(array_merge(...$pages))->toEqualCanonicalizing($made);
});

it('refuses a bad cursor, a cursor of another list and a cursor of another user with 422 on cursor', function () {
    $worker = A::worker();
    foreach (range(1, 3) as $i) {
        A::application(A::task(T::poster(0)), $worker, ['created_at' => now()->subMinutes($i)]);
    }
    $cursor = A::mine($worker, ['per_page' => 1])->assertOk()->json('meta.next_cursor');

    AuthFixtures::assertValidationError(A::mine($worker, ['cursor' => 'not-a-cursor']), 'cursor');
    AuthFixtures::assertValidationError(A::mine(A::worker(), ['cursor' => $cursor]), 'cursor');
    AuthFixtures::assertValidationError(A::call($worker, 'GET', '/api/v1/me/tasks', ['cursor' => $cursor]), 'cursor');
});

it('refuses a bad status or per_page with 422 (:dataset)', function (array $query, string $field) {
    AuthFixtures::assertValidationError(A::mine(A::worker(), $query), $field);
})->with([
    'unknown status' => [['status' => 'everything'], 'status'],
    'per_page zero' => [['per_page' => 0], 'per_page'],
    'per_page 51' => [['per_page' => 51], 'per_page'],
]);

it('lists nothing for a worker with no applications and requires authentication', function () {
    expect(A::mine(A::worker())->assertOk()->json('data'))->toBe([]);
    A::guest()->getJson('/api/v1/me/applications')->assertUnauthorized();
});

it('still lists an application whose task is no longer open, with its small task block', function () {
    $worker = A::worker();
    [$task, $application] = A::assigned(T::poster(0), A::worker(), []);
    $mine = A::application($task, $worker, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    $item = A::mine($worker)->assertOk()->json('data.0');

    expect($item['ulid'])->toBe($mine->ulid)
        ->and($item['status'])->toBe('not_selected')
        ->and($item['task'])->toEqual(['ulid' => $task->ulid, 'title' => $task->title, 'points' => $task->points, 'deadline_at' => $task->deadline_at->toIso8601ZuluString()]);
    expect($application->status)->toBe(ApplicationStatus::Accepted);
});
