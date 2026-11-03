<?php

use App\Enums\TaskPhotoKind;
use Illuminate\Support\Facades\URL;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 19 and Q27: every Phase 6 limiter answers 429 with Retry-After
| once its budget is spent, refused requests included, and another user (or
| another task, for the signed photos) keeps its own budget.
*/

beforeEach(fn () => W::boot(...W::ROUTES));

it('allows 30 start, proof and confirm requests per user per hour, then 429', function () {
    [$poster, $worker] = W::pair();
    $task = W::proofSubmitted($poster, $worker);
    $statuses = [];

    foreach (range(1, 30) as $i) {
        $statuses[] = W::confirm($poster, $task)->getStatusCode();
    }

    expect($statuses)->toBe(array_fill(0, 30, 200));
    AuthFixtures::assertThrottled(W::confirm($poster, $task));
    AuthFixtures::assertThrottled(W::start($poster, $task));
    expect(W::proof($worker, $task)->getStatusCode())->not->toBe(429);
});

it('counts refused start and proof requests in the same budget', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 15) as $i) {
        W::proof($worker, $task);
        W::start($worker, $task, ['lat' => 'north']);
    }

    AuthFixtures::assertThrottled(W::startNear($worker, $task));
});

it('allows 30 chat messages per user per minute, then 429, and the other side keeps its budget', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 30) as $i) {
        W::say($worker, $task, "Mensahe {$i}")->assertCreated();
    }

    AuthFixtures::assertThrottled(W::say($worker, $task, 'Isa pa'));
    W::say($poster, $task, 'Sagot')->assertCreated();
    $this->travel(61)->seconds();
    W::say($worker, $task, 'Bagong minuto')->assertCreated();
});

it('allows 20 chat images per user per hour, then 429 on images while text still goes through', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 20) as $i) {
        $this->travel(4)->seconds();
        W::send($worker, $task, ['image' => ImageFixtures::fakeJpeg(40, 30)])->assertCreated();
    }

    AuthFixtures::assertThrottled(W::send($worker, $task, ['image' => ImageFixtures::fakeJpeg(40, 30)]));
    W::say($worker, $task, 'Text pa rin')->assertCreated();
});

it('allows 120 read markers per user per minute, then 429', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 120) as $i) {
        W::markRead($worker, $task)->assertOk();
    }

    AuthFixtures::assertThrottled(W::markRead($worker, $task));
    W::markRead($poster, $task)->assertOk();
});

it('allows 60 notification reads per user per minute, then 429', function () {
    [$poster, $worker] = W::pair();

    foreach (range(1, 60) as $i) {
        W::readNotifications($worker)->assertOk();
    }

    AuthFixtures::assertThrottled(W::readNotifications($worker));
    W::readNotifications($poster)->assertOk();
});

it('allows 60 signed work photo requests per task and address per minute, then 429', function () {
    [$poster, $worker] = W::pair();
    $task = W::started($poster, $worker);
    W::workPhotos($task, TaskPhotoKind::Before, 1);
    $other = W::started(TaskFixtures::poster(1000), A::worker());
    W::workPhotos($other, TaskPhotoKind::Before, 1);
    $url = fn ($t) => URL::temporarySignedRoute('api.v1.tasks.work-photos.show', now()->addMinutes(30), ['task' => $t->ulid, 'kind' => 'before', 'sort' => 0]);

    foreach (range(1, 60) as $i) {
        A::guest()->get($url($task))->assertOk();
    }

    AuthFixtures::assertThrottled(A::guest()->getJson($url($task)));
    A::guest()->get($url($other))->assertOk();
});
