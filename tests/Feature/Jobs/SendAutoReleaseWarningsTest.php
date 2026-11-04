<?php

use App\Enums\TaskStatus;
use App\Jobs\SendAutoReleaseWarnings;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13 and Q19: the poster hears once, timers.auto_release_warning_hours
| (2) before the automatic release. The stamp is an atomic UPDATE ... WHERE
| auto_release_warned_at IS NULL that never bumps version.
*/

beforeEach(fn () => W::boot());

function runWarnings(): void
{
    app()->call([new SendAutoReleaseWarnings, 'handle']);
}

function releasingIn(int $minutes, array $attributes = []): Task
{
    [$poster, $worker] = W::pair();
    $task = W::proofSubmitted($poster, $worker, $attributes + ['title' => 'Car wash sa Piapi']);
    DB::table('tasks')->where('id', $task->id)->update(['auto_release_at' => now()->addMinutes($minutes)]);

    return $task->fresh();
}

it('warns the poster once when the release is 1 hour 50 minutes away, as a row and a push', function () {
    $task = releasingIn(110);
    W::devices($task->poster, 1);

    runWarnings();

    $notices = A::notices($task->poster_id, 'auto_release_soon');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['task_ulid'])->toBe($task->ulid)
        ->and(A::noticeCount($task->worker_id))->toBe(0)
        ->and(W::pushKinds($task->poster))->toBe(['auto_release_soon'])
        ->and(DB::table('tasks')->where('id', $task->id)->value('auto_release_warned_at'))->not->toBeNull();

    foreach (T::SECRET_STRINGS as $secret) {
        expect(json_encode($notices[0]['data']))->not->toContain($secret);
    }
});

it('does not warn again on the next run', function () {
    $task = releasingIn(110);

    runWarnings();
    runWarnings();

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(1);
});

it('does not warn while the release is 3 hours away', function () {
    $task = releasingIn(180);

    runWarnings();

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(0)
        ->and(DB::table('tasks')->where('id', $task->id)->value('auto_release_warned_at'))->toBeNull();
});

it('follows timers.auto_release_warning_hours', function () {
    W::setSetting('timers', 'auto_release_warning_hours', 4);
    $task = releasingIn(180);

    runWarnings();

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(1);
});

it('does not warn about a task that is no longer waiting for release (:dataset)', function (TaskStatus $status) {
    $task = releasingIn(110);
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);

    runWarnings();

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(0);
})->with([TaskStatus::Completed, TaskStatus::Disputed]);

it('does not warn about a release that is already past', function () {
    $task = releasingIn(-10);

    runWarnings();

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(0);
});

it('never bumps the task version', function () {
    $task = releasingIn(110);

    runWarnings();

    expect($task->fresh()->version)->toBe($task->version);
});

it('leaves the stamp unset when the warning cannot be sent, so the next run warns', function () {
    Exceptions::fake();
    $task = releasingIn(110);
    $failing = true;
    Event::listen('eloquent.retrieved: '.User::class, function () use (&$failing) {
        if ($failing) {
            throw new RuntimeException('Lost the database connection');
        }
    });

    runWarnings();

    expect(DB::table('tasks')->where('id', $task->id)->value('auto_release_warned_at'))->toBeNull()
        ->and(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(0);
    Exceptions::assertReported(RuntimeException::class);

    $failing = false;
    runWarnings();

    expect(DB::table('tasks')->where('id', $task->id)->value('auto_release_warned_at'))->not->toBeNull()
        ->and(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(1);
});
