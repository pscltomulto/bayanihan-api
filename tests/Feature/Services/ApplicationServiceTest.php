<?php

use App\Enums\TaskModeration;
use App\Exceptions\Domain\TaskUnderReview;
use App\Services\ApplicationService;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

it('refuses to apply to a task held for review with TaskUnderReview, as accept does (code LOW-6)', function (TaskModeration $moderation) {
    $task = A::task(T::poster(0), ['moderation' => $moderation]);

    app(ApplicationService::class)->apply(A::worker(), $task, A::applyBody(), []);
})->with([TaskModeration::Held, TaskModeration::Hidden])->throws(TaskUnderReview::class);
