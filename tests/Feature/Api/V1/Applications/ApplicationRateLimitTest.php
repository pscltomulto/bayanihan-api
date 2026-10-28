<?php

use App\Models\Application;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

it('allows 20 apply and withdraw requests per user per hour, refused applies included, then answers 429 with Retry-After', function () {
    $worker = A::worker();
    $task = A::task(T::poster(0));
    $statuses = [A::apply($worker, $task)->getStatusCode()];

    foreach (range(1, 19) as $i) {
        $statuses[] = A::apply($worker, $task)->getStatusCode();
    }

    expect($statuses)->toBe([201, ...array_fill(0, 19, 409)]);
    AuthFixtures::assertThrottled(A::apply($worker, $task));
    AuthFixtures::assertThrottled(A::withdrawApplication($worker, Application::query()->where('worker_id', $worker->id)->firstOrFail()));
    expect(A::apply(A::worker(), $task)->getStatusCode())->toBe(201);
});

it('shares the budget of applies and withdrawals of one application', function () {
    $worker = A::worker();
    $statuses = [];

    foreach (range(1, 10) as $i) {
        $task = A::task(T::poster(0));
        $created = A::apply($worker, $task);
        $statuses[] = $created->getStatusCode();
        $statuses[] = A::withdrawApplication($worker, $created->json('data.ulid'))->getStatusCode();
    }

    expect($statuses)->toBe(array_merge(...array_fill(0, 10, [201, 204])));
    AuthFixtures::assertThrottled(A::apply($worker, A::task(T::poster(0))));
});

it('allows 30 message posts per user per hour, refused ones included, then answers 429', function () {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);
    $statuses = [];

    foreach (range(1, 30) as $i) {
        $statuses[] = A::message($worker, $application, "Tanong {$i}")->getStatusCode();
    }

    expect($statuses)->toBe([201, 201, 201, ...array_fill(0, 27, 409)]);
    AuthFixtures::assertThrottled(A::message($worker, $application, 'Isa pa'));
    expect(A::message($task->poster, $application, 'Sagot')->getStatusCode())->toBe(201);
});

it('allows 60 decisions per user per hour across shortlist, close and accept, then answers 429', function () {
    $task = A::task(T::poster(0));
    [[, $application]] = A::pendingApplicants($task, 1);
    $statuses = [];

    foreach (range(1, 30) as $i) {
        $statuses[] = A::shortlist($task->poster, $application, $i % 2 === 1)->getStatusCode();
        $statuses[] = A::close($task->poster, $task)->getStatusCode();
    }

    expect(array_unique($statuses))->toBe([200]);
    AuthFixtures::assertThrottled(A::shortlist($task->poster, $application));
    AuthFixtures::assertThrottled(A::close($task->poster, $task));
    AuthFixtures::assertThrottled(A::accept($task->poster, $application));
    expect(A::shortlist(T::poster(0), $application)->getStatusCode())->not->toBe(429);
});

it('counts the worker dropout against the decisions budget of the worker, not of the poster', function () {
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task] = A::assigned($poster, $worker);
    $other = A::task(T::poster(0));

    foreach (range(1, 59) as $i) {
        A::close($worker, $other)->getStatusCode();
    }
    A::dropout($worker, $task)->assertOk();

    AuthFixtures::assertThrottled(A::dropout($worker, $task));
    expect(A::close($poster, $other)->getStatusCode())->not->toBe(429);
});

it('does not limit reads (:dataset)', function (string $which) {
    $task = A::task(T::poster(0));
    $worker = A::worker();
    $application = A::application($task, $worker);

    foreach (range(1, 70) as $i) {
        $response = match ($which) {
            'applicant list' => A::applicants($task->poster, $task),
            'application' => A::show($worker, $application),
            'messages' => A::messages($worker, $application),
            'my applications' => A::mine($worker),
        };

        expect($response->getStatusCode())->toBe(200);
    }
})->with(['applicant list', 'application', 'messages', 'my applications']);

it('limits each user on their own', function () {
    $task = A::task(T::poster(0));
    $busy = A::worker();
    $calm = A::worker();

    foreach (range(1, 20) as $i) {
        A::apply($busy, $task);
    }

    AuthFixtures::assertThrottled(A::apply($busy, $task));
    expect(A::apply($calm, $task)->getStatusCode())->toBe(201);
});
