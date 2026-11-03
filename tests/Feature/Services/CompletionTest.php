<?php

use App\Enums\CompletedBy;
use App\Enums\TaskStatus;
use App\Jobs\RefreshTaskBands;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 11: the completion core shared by confirm and auto-release, driven
| here through TaskService::autoRelease. Expected balances: a 300-point task
| pays the fee max(intdiv(300 * 5, 100), 10) = 15, so the worker receives 285.
*/

beforeEach(fn () => W::boot());

function completion(): TaskService
{
    return app(TaskService::class);
}

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function dueWorld(int $posterStanding = 100, int $workerStanding = 100): array
{
    [$poster, $worker] = W::pair($posterStanding, $workerStanding);
    $worker->forceFill(['display_name' => 'Ben'])->save();

    return ['poster' => $poster, 'worker' => $worker->fresh(), 'task' => W::due($poster, $worker, ['title' => 'Car wash sa Piapi'])];
}

it('completes a due task: completed, completed_by auto_release, completed_at now, version + 1', function () {
    $w = dueWorld();
    $this->freezeSecond();

    $result = completion()->autoRelease($w['task']);

    $fresh = $w['task']->fresh();
    expect($result)->toBeInstanceOf(Task::class)
        ->and($fresh->status)->toBe(TaskStatus::Completed)
        ->and($fresh->completed_by)->toBe(CompletedBy::AutoRelease)
        ->and($fresh->completed_at->toIso8601ZuluString())->toBe(now()->utc()->toIso8601ZuluString())
        ->and($fresh->version)->toBe($w['task']->version + 1);
});

it('pays a 300-point task: poster locked -300, worker +285 available and lifetime_earned, platform +15, one balanced group', function () {
    $w = dueWorld();
    $poster = WF::wallet($w['poster']);
    $worker = WF::wallet($w['worker']);
    $platform = WF::wallet(WF::platform());

    completion()->autoRelease($w['task']);

    expect(WF::wallet($w['poster'])->locked)->toBe($poster->locked - 300)
        ->and(WF::wallet($w['poster'])->available)->toBe($poster->available)
        ->and(WF::wallet($w['worker'])->available)->toBe($worker->available + 285)
        ->and(WF::wallet($w['worker'])->lifetime_earned)->toBe($worker->lifetime_earned + 285)
        ->and(WF::wallet(WF::platform())->available)->toBe($platform->available + 15)
        ->and(W::settleGroups($w['task']))->toBe(1)
        ->and(T::ledgerLegs($w['task'], 'escrow_release'))->toBe([[$w['poster']->id, 'locked', -300]])
        ->and(T::ledgerLegs($w['task'], 'task_payout'))->toBe([[$w['worker']->id, 'available', 285]])
        ->and(T::ledgerLegs($w['task'], 'platform_fee'))->toBe([[WF::platform()->id, 'available', 15]]);
    W::assertGroupsBalanced($w['task']);
    W::assertLedgerClean();
    expect(Artisan::call('ledger:check'))->toBe(0);
});

it('rewards both standings by 2, capped at 100', function () {
    $w = dueWorld(posterStanding: 90, workerStanding: 99);

    completion()->autoRelease($w['task']);

    expect(A::standing($w['poster']))->toBe(92)
        ->and(A::standing($w['worker']))->toBe(100);
});

it('queues a band refresh for both users after the completion commits', function () {
    Queue::fake();
    $w = dueWorld(posterStanding: 90, workerStanding: 90);

    DB::transaction(function () use ($w) {
        completion()->autoRelease($w['task']);
        Queue::assertNotPushed(RefreshTaskBands::class);
    });

    Queue::assertPushed(RefreshTaskBands::class, fn (RefreshTaskBands $job) => $job->uniqueId() === (string) $w['poster']->id);
    Queue::assertPushed(RefreshTaskBands::class, fn (RefreshTaskBands $job) => $job->uniqueId() === (string) $w['worker']->id);
});

it('moves another open task of a poster at 78 from band 1 to band 2 once the reward lifts them to 80', function () {
    $w = dueWorld(posterStanding: 78);
    $other = A::task($w['poster']);
    expect($other->fresh()->standing_band)->toBe(1);

    completion()->autoRelease($w['task']);

    expect(A::standing($w['poster']))->toBe(80)
        ->and($other->fresh()->standing_band)->toBe(2);
});

it('counts tasks_done and last_completed_at for the worker only', function () {
    $w = dueWorld();
    $this->freezeSecond();
    $posterStats = W::stats($w['poster']);

    completion()->autoRelease($w['task']);

    $worker = W::stats($w['worker']);
    $poster = W::stats($w['poster']);
    expect((int) $worker->tasks_done)->toBe(1)
        ->and(Carbon::parse($worker->last_completed_at)->toIso8601ZuluString())->toBe(now()->utc()->toIso8601ZuluString())
        ->and((int) $poster->tasks_done)->toBe((int) $posterStats->tasks_done)
        ->and($poster->last_completed_at)->toBe($posterStats->last_completed_at)
        ->and((int) $poster->tasks_posted)->toBe((int) $posterStats->tasks_posted);
});

it('creates the worker category row at 1 and then counts it to 2', function () {
    $w = dueWorld();
    expect(W::categoryDone($w['worker']))->toBeNull();

    completion()->autoRelease($w['task']);
    expect(W::categoryDone($w['worker']))->toBe(1)
        ->and(W::categoryDone($w['poster']))->toBeNull();

    $second = W::due(T::poster(1000), $w['worker']);
    completion()->autoRelease($second);
    expect(W::categoryDone($w['worker']))->toBe(2)
        ->and((int) W::stats($w['worker'])->tasks_done)->toBe(2);
});

it('hides the exact pin from the worker 7 days after completion, never from the poster', function () {
    $w = dueWorld();
    $this->freezeSecond();

    completion()->autoRelease($w['task']);

    $hiddenAt = Carbon::parse(DB::table('task_locations')->where('task_id', $w['task']->id)->value('hidden_at'));
    expect($hiddenAt->toIso8601ZuluString())->toBe(now()->addDays(7)->utc()->toIso8601ZuluString());

    $this->travel(6)->days();
    expect(W::show($w['worker'], $w['task'])->assertOk()->json('data'))->toHaveKey('location');

    $this->travel(1)->days();
    $asWorker = W::show($w['worker'], $w['task'])->assertOk();
    expect($asWorker->json('data'))->not->toHaveKey('location')
        ->and(W::show($w['poster'], $w['task'])->assertOk()->json('data.location.landmark'))->toBe(T::LANDMARK);
    T::assertNoExactPin($asWorker);
});

it('follows timers.pin_hide_days', function () {
    W::setSetting('timers', 'pin_hide_days', 3);
    $w = dueWorld();
    $this->freezeSecond();

    completion()->autoRelease($w['task']);

    expect(Carbon::parse(DB::table('task_locations')->where('task_id', $w['task']->id)->value('hidden_at'))->toIso8601ZuluString())
        ->toBe(now()->addDays(3)->utc()->toIso8601ZuluString());
});

it('tells both sides with completed: the worker body names the points received', function () {
    $w = dueWorld();
    W::devices($w['worker'], 2);
    W::devices($w['poster'], 1);

    completion()->autoRelease($w['task']);

    $toWorker = A::notices($w['worker'], 'completed');
    expect($toWorker)->toHaveCount(1)
        ->and($toWorker[0]['data']['body'])->toBe('You received 285 points for "Car wash sa Piapi".')
        ->and($toWorker[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(A::noticeCount($w['poster'], 'completed'))->toBe(1)
        ->and(W::pushKinds($w['worker']))->toBe(['completed', 'completed'])
        ->and(W::pushKinds($w['poster']))->toBe(['completed']);
});

it('writes the system message for an automatic release', function () {
    $w = dueWorld();

    completion()->autoRelease($w['task']);

    expect(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->pluck('body')->all())->toBe(['Points were released automatically.']);
});

it('commits nothing when the payout fails', function () {
    $w = dueWorld(posterStanding: 90, workerStanding: 90);
    $before = WF::state();
    DB::beforeExecuting(function (string $sql) {
        if (str_contains(strtolower($sql), 'insert into `ledger_entries`')) {
            throw new RuntimeException('simulated ledger failure');
        }
    });

    expect(fn () => completion()->autoRelease($w['task']))->toThrow(RuntimeException::class);

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($fresh->completed_at)->toBeNull()
        ->and($fresh->version)->toBe($w['task']->version)
        ->and(DB::table('task_locations')->where('task_id', $w['task']->id)->value('hidden_at'))->toBeNull()
        ->and((int) W::stats($w['worker'])->tasks_done)->toBe(0)
        ->and(W::categoryDone($w['worker']))->toBeNull()
        ->and(A::standing($w['poster']))->toBe(90)
        ->and(A::standing($w['worker']))->toBe(90)
        ->and(DB::table('chat_messages')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(WF::state())->toBe($before);
});

it('skips a task whose auto-release time has not come and writes nothing', function () {
    [$poster, $worker] = W::pair();
    $task = W::proofSubmitted($poster, $worker, [], hours: 1);
    $before = WF::state();

    expect(completion()->autoRelease($task))->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($task->fresh()->version)->toBe($task->version)
        ->and(WF::state())->toBe($before)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('skips a task that is :dataset and writes nothing', function (TaskStatus $status) {
    $w = dueWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status->value]);
    $before = WF::state();

    expect(completion()->autoRelease($w['task']->fresh()))->toBeNull()
        ->and($w['task']->fresh()->status)->toBe($status)
        ->and(WF::state())->toBe($before)
        ->and(W::settleGroups($w['task']))->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
})->with([TaskStatus::Completed, TaskStatus::Disputed, TaskStatus::InProgress]);

it('re-reads the task under the lock instead of trusting the model it is given', function () {
    $w = dueWorld();
    $stale = $w['task'];
    DB::table('tasks')->where('id', $stale->id)->update(['status' => 'disputed']);

    expect(completion()->autoRelease($stale))->toBeNull()
        ->and(W::settleGroups($stale))->toBe(0);
});
