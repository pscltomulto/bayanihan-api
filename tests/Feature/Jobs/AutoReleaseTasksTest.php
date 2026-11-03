<?php

use App\Enums\TaskStatus;
use App\Jobs\AutoReleaseTasks;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13: AutoReleaseTasks selects due proof_submitted tasks with a plain
| indexed query and completes each through TaskService::autoRelease, which
| re-checks everything under the task lock. One task failing never stops the batch.
*/

beforeEach(fn () => W::boot());

function runAutoRelease(): void
{
    app()->call([new AutoReleaseTasks, 'handle']);
}

/**
 * @return list<Task>
 */
function dueTasks(int $count): array
{
    $tasks = [];

    for ($i = 0; $i < $count; $i++) {
        [$poster, $worker] = W::pair();
        $tasks[] = W::due($poster, $worker);
    }

    return $tasks;
}

function jobFootprint(): array
{
    return [
        'ledger' => DB::table('ledger_entries')->count(),
        'notifications' => DB::table('notifications')->count(),
        'versions' => DB::table('tasks')->orderBy('id')->pluck('version', 'id')->all(),
        'wallets' => WF::snapshot(),
    ];
}

it('is a queued job', function () {
    expect(new AutoReleaseTasks)->toBeInstanceOf(ShouldQueue::class);
});

it('completes every due task by auto_release and leaves one not yet due untouched', function () {
    $due = dueTasks(3);
    [$poster, $worker] = W::pair();
    $notYet = W::proofSubmitted($poster, $worker, [], hours: 2);
    $wallets = array_map(fn (Task $t) => [WF::wallet($t->poster_id)->locked, WF::wallet($t->worker_id)->available], $due);

    runAutoRelease();

    foreach ($due as $i => $task) {
        $fresh = $task->fresh();
        expect($fresh->status)->toBe(TaskStatus::Completed)
            ->and($fresh->completed_by?->value)->toBe('auto_release')
            ->and(WF::wallet($task->poster_id)->locked)->toBe($wallets[$i][0] - 300)
            ->and(WF::wallet($task->worker_id)->available)->toBe($wallets[$i][1] + 285)
            ->and(W::settleGroups($task))->toBe(1)
            ->and(A::noticeCount($task->poster_id, 'completed'))->toBe(1)
            ->and(A::noticeCount($task->worker_id, 'completed'))->toBe(1);
        W::assertGroupsBalanced($task);
    }

    expect($notYet->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($notYet->fresh()->version)->toBe($notYet->version)
        ->and(W::settleGroups($notYet))->toBe(0);
    W::assertLedgerClean();
});

it('writes nothing on a second run', function () {
    dueTasks(3);
    runAutoRelease();
    $after = jobFootprint();

    runAutoRelease();

    expect(jobFootprint())->toBe($after);
});

it('reports a task whose payout fails, skips it, and still completes the others', function () {
    Exceptions::fake();
    [$broken, $a, $b] = dueTasks(3);
    DB::table('tasks')->where('id', $broken->id)->update(['fee' => 301]);

    runAutoRelease();

    expect($broken->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and(W::settleGroups($broken))->toBe(0)
        ->and($a->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($b->fresh()->status)->toBe(TaskStatus::Completed);
    Exceptions::assertReported(fn (Throwable $e) => true);
});

it('skips a task the poster confirmed between the select and the lock, without an error', function () {
    Exceptions::fake();
    [$task] = dueTasks(1);
    $confirmed = false;
    DB::beforeExecuting(function (string $sql) use ($task, &$confirmed) {
        if (! $confirmed && str_contains(strtolower($sql), 'for update') && str_contains(strtolower($sql), '`tasks`')) {
            $confirmed = true;
            app(TaskService::class)->confirm($task->poster, $task->fresh());
        }
    });

    runAutoRelease();

    expect($confirmed)->toBeTrue()
        ->and($task->fresh()->completed_by?->value)->toBe('poster')
        ->and(W::settleGroups($task))->toBe(1)
        ->and(A::noticeCount($task->worker_id, 'completed'))->toBe(1);
    Exceptions::assertNothingReported();
});

it('ignores tasks in any other status even when auto_release_at has passed (:dataset)', function (TaskStatus $status) {
    [$task] = dueTasks(1);
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);

    runAutoRelease();

    expect($task->fresh()->status)->toBe($status)
        ->and(W::settleGroups($task))->toBe(0);
})->with([TaskStatus::Disputed, TaskStatus::InProgress, TaskStatus::Cancelled]);

it('works through more than one batch of 100', function () {
    [$poster, $worker] = W::pair();
    $template = W::due($poster, $worker);
    $ids = [$template->id];

    for ($i = 0; $i < 104; $i++) {
        $copy = T::lockedTask(T::poster(300), 300, [
            'status' => TaskStatus::ProofSubmitted, 'worker_id' => $worker->id, 'applications_open' => false, 'proof_photos_required' => false,
            'started_at' => now()->subDays(2), 'proof_submitted_at' => now()->subHours(25), 'auto_release_at' => now()->subHour(),
        ]);
        $ids[] = $copy->id;
    }

    runAutoRelease();

    expect(DB::table('tasks')->whereIn('id', $ids)->where('status', 'completed')->count())->toBe(105);
    W::assertLedgerClean();
});
