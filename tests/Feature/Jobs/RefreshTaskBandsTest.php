<?php

use App\Enums\StandingReason;
use App\Enums\TaskStatus;
use App\Jobs\RefreshTaskBands;
use App\Services\StandingService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

/*
| Lead decision, fix round 1 (code HIGH, M1): the band refresh is a queued job
| dispatched after commit, unique per user, retried, reading standing with a
| plain SELECT and updating tasks without a JOIN. A failing refresh never turns
| a committed request into a 500 and never drops its notifications.
*/

beforeEach(fn () => A::boot());

function failBandRefresh(): void
{
    DB::beforeExecuting(function (string $sql) {
        $sql = strtolower($sql);

        if (str_starts_with($sql, 'update') && str_contains($sql, 'standing_band') && str_contains($sql, 'poster_id')) {
            throw new RuntimeException('simulated band refresh failure');
        }
    });
}

it('is queued, unique per user until it starts, retried and dispatched after commit', function () {
    $job = new RefreshTaskBands(42);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe('42')
        ->and($job->tries)->toBeGreaterThan(1)
        ->and($job->afterCommit)->toBeTrue();
});

it('moves the open and assigned tasks of the user to the band of the current standing, and nothing else', function () {
    $poster = A::worker(standing: 100);
    $open = T::task($poster, ['standing_band' => 2]);
    $assigned = T::assignedTask($poster, T::viewer());
    $assigned->forceFill(['standing_band' => 2])->save();
    $done = T::task($poster, ['status' => TaskStatus::Completed, 'worker_id' => T::viewer()->id, 'standing_band' => 2]);
    $other = T::task(A::worker(standing: 100), ['standing_band' => 2]);
    DB::table('user_stats')->where('user_id', $poster->id)->update(['standing' => 40]);

    (new RefreshTaskBands($poster->id))->handle(app(StandingService::class));

    expect($open->fresh()->standing_band)->toBe(0)
        ->and($assigned->fresh()->standing_band)->toBe(0)
        ->and($done->fresh()->standing_band)->toBe(2)
        ->and($other->fresh()->standing_band)->toBe(2);
});

it('updates tasks without joining user_stats', function () {
    $poster = A::worker(standing: 70);
    T::task($poster, ['standing_band' => 2]);
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });

    app(StandingService::class)->refreshTaskBands($poster->id);

    $updates = array_values(array_filter($statements, fn (string $sql) => str_starts_with($sql, 'update')));
    expect($updates)->toHaveCount(1)
        ->and($updates[0])->not->toContain('join');
});

it('is pushed after a standing change commits and not when it rolls back', function () {
    Queue::fake();
    $user = A::worker();

    DB::transaction(fn () => app(StandingService::class)->penalise($user->id, StandingReason::WorkerDropout));
    Queue::assertPushed(RefreshTaskBands::class, fn (RefreshTaskBands $job) => $job->userId === $user->id);

    Queue::fake();
    try {
        DB::transaction(function () use ($user) {
            app(StandingService::class)->reward($user->id);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    Queue::assertNotPushed(RefreshTaskBands::class);
});

it('is pushed after a task is posted', function () {
    Queue::fake();
    $poster = T::poster(1000);

    T::post($poster, T::payload())->assertCreated();

    Queue::assertPushed(RefreshTaskBands::class, fn (RefreshTaskBands $job) => $job->userId === $poster->id);
});

it('keeps a committed cancel a 200 with its penalty, refund and notices when the refresh fails', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, ['created_at' => now()->subHours(2)]);
    failBandRefresh();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1)
        ->and(A::noticeCount(null, 'cancelled'))->toBe(1);
});

it('keeps a committed dropout a 200 with its penalty and notices when the refresh fails', function () {
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task] = A::assigned($poster, $worker, [], 1);
    failBandRefresh();

    A::dropout($worker, $task)->assertOk();

    expect(A::standing($worker))->toBe(90)
        ->and(A::noticeCount($worker, 'standing_lowered'))->toBe(1)
        ->and(A::noticeCount($poster, 'task_reopened'))->toBe(1)
        ->and(A::noticeCount(null, 'task_reopened'))->toBe(2);
});

it('stays unique for 15 minutes and never runs twice at once for one user', function () {
    $job = new RefreshTaskBands(42);
    $middleware = collect($job->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);

    expect($job->uniqueFor)->toBe(900)
        ->and($middleware)->not->toBeNull()
        ->and($middleware->key)->toBe('42')
        ->and($middleware->releaseAfter)->toBeGreaterThan(0);
});

it('lets the overlap lock expire after the Horizon timeout, so a killed worker cannot hold it forever', function () {
    $middleware = collect((new RefreshTaskBands(42))->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);

    expect($middleware->expiresAfter)->toBeGreaterThan(0)
        ->and($middleware->expiresAfter)->toBeGreaterThan(config('horizon.defaults.supervisor-1.timeout'));
});

it('waits while another refresh for the same user holds the lock, and runs once it is free', function () {
    $poster = A::worker(standing: 100);
    $task = T::task($poster, ['standing_band' => 2]);
    DB::table('user_stats')->where('user_id', $poster->id)->update(['standing' => 40]);
    $job = new RefreshTaskBands($poster->id);
    $middleware = $job->middleware()[0];
    $run = fn () => $middleware->handle($job, fn (RefreshTaskBands $job) => $job->handle(app(StandingService::class)));
    $lock = Cache::lock($middleware->getLockKey($job), 60);
    $lock->get();

    $run();
    expect($task->fresh()->standing_band)->toBe(2);

    $lock->release();
    $run();
    expect($task->fresh()->standing_band)->toBe(0);
});
