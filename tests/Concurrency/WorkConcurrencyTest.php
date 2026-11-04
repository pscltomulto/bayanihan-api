<?php

use App\Enums\TaskCancelReason;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Services\ChatService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 17. Separate PHP processes race real requests and real jobs
| (tests/Support/task-op.php), released together by the READY/GO barrier;
| TaskRace::overlapping proves they overlapped. Every race ends with a clean
| ledger and the Phase 6 invariants. A 300-point task pays 285 to the worker
| and 15 to the platform.
*/

beforeEach(fn () => W::boot());

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, int>
 */
function workOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? (string) $result['status'] : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function workBody(array $body): string
{
    return base64_encode((string) json_encode($body));
}

/**
 * Settles at most once, every group sums to zero, and a completed task has
 * its counters, hidden pin and completion stamps.
 */
function assertWorkInvariants(Task $task): void
{
    $fresh = $task->fresh();
    expect(W::settleGroups($fresh))->toBeLessThanOrEqual(1);
    W::assertGroupsBalanced($fresh);

    if ($fresh->status === TaskStatus::Completed) {
        expect(W::settleGroups($fresh))->toBe(1)
            ->and($fresh->completed_at)->not->toBeNull()
            ->and($fresh->completed_by)->not->toBeNull()
            ->and(DB::table('task_locations')->where('task_id', $fresh->id)->value('hidden_at'))->not->toBeNull();
    }

    if (in_array($fresh->status, [TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Completed], true)) {
        expect($fresh->started_at)->not->toBeNull();
    }

    W::assertLedgerClean();
}

function workReset(): Closure
{
    return fn () => test()->truncateTablesForAllConnections();
}

it('refuses ChatService::system outside a transaction with a LogicException and writes nothing', function () {
    [$poster, $worker] = W::pair();
    $task = W::started($poster, $worker);

    expect(fn () => app(ChatService::class)->system($task, 'Ben started the task.'))->toThrow(LogicException::class)
        ->and(DB::table('chat_messages')->count())->toBe(0);
});

it('pays exactly once when the poster confirms while the auto-release job runs', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair(90, 90);
        $task = W::due($poster, $worker);

        return [[$task, $poster, $worker], [['confirm', AuthFixtures::token($poster), $task->ulid], ['job-auto-release', '-', '-']]];
    }, workReset());

    [$task, $poster, $worker] = $context;
    $fresh = $task->fresh();
    expect($results[0]['status'])->toBe(200)
        ->and($results[1]['ok'])->toBeTrue()
        ->and($fresh->status)->toBe(TaskStatus::Completed)
        ->and($fresh->completed_by?->value)->toBeIn(['poster', 'auto_release'])
        ->and(W::settleGroups($task))->toBe(1)
        ->and(A::noticeCount($poster, 'completed'))->toBe(1)
        ->and(A::noticeCount($worker, 'completed'))->toBe(1)
        ->and(A::standing($poster))->toBe(92)
        ->and(A::standing($worker))->toBe(92)
        ->and((int) W::stats($worker)->tasks_done)->toBe(1)
        ->and(W::categoryDone($worker))->toBe(1)
        ->and(WF::wallet($worker)->available)->toBe(285);
    assertWorkInvariants($task);
})->repeat(3);

it('answers both of two confirms with 200 and pays once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair();
        $task = W::proofSubmitted($poster, $worker);
        $token = AuthFixtures::token($poster);

        return [[$task, $worker], [['confirm', $token, $task->ulid], ['confirm', $token, $task->ulid]]];
    }, workReset());

    [$task, $worker] = $context;
    expect(workOutcomes($results))->toBe(['200' => 2])
        ->and(W::settleGroups($task))->toBe(1)
        ->and($task->fresh()->version)->toBe($task->version + 1)
        ->and(A::noticeCount($worker, 'completed'))->toBe(1)
        ->and(A::standing($worker))->toBe(100);
    assertWorkInvariants($task);
})->repeat(2);

it('completes each of 3 due tasks once when two auto-release jobs run at once', function () {
    [$tasks] = TaskRace::overlapping(function () {
        $tasks = [];
        foreach (range(1, 3) as $i) {
            [$poster, $worker] = W::pair();
            $tasks[] = W::due($poster, $worker);
        }

        return [$tasks, [['job-auto-release', '-', '-'], ['job-auto-release', '-', '-']]];
    }, workReset());

    expect(DB::table('ledger_entries')->where('idempotency_key', 'like', 'settle:task:%')->distinct()->count('group_ulid'))->toBe(3)
        ->and(A::noticeCount(null, 'completed'))->toBe(6);

    foreach ($tasks as $task) {
        expect($task->fresh()->status)->toBe(TaskStatus::Completed);
        assertWorkInvariants($task);
    }
})->repeat(2);

it('refunds each expired task once when two expiry jobs run at once', function () {
    [$tasks] = TaskRace::overlapping(function () {
        $tasks = [];
        foreach (range(1, 2) as $i) {
            $task = A::lockedTask(T::poster(1000));
            A::pendingApplicants($task, 1);
            DB::table('tasks')->where('id', $task->id)->update(['deadline_at' => now()->subHour()]);
            $tasks[] = $task->fresh();
        }

        return [$tasks, [['job-expire', '-', '-'], ['job-expire', '-', '-']]];
    }, workReset());

    foreach ($tasks as $task) {
        expect($task->fresh()->cancel_reason)->toBe(TaskCancelReason::Expired)
            ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
            ->and(A::noticeCount($task->poster_id, 'task_expired'))->toBe(1);
        A::assertInvariants($task);
    }

    expect(A::noticeCount(null, 'task_expired'))->toBe(4);
    W::assertLedgerClean();
})->repeat(2);

it('refunds once when the expiry job and the poster cancel race', function () {
    [$task, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask(T::poster(1000));
        DB::table('tasks')->where('id', $task->id)->update(['deadline_at' => now()->subHour()]);

        return [$task->fresh(), [['job-expire', '-', '-'], ['cancel', AuthFixtures::token($task->poster), $task->ulid]]];
    }, workReset());

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->version)->toBe($task->version + 1)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(WF::wallet($task->poster_id)->available)->toBe(1000)
        ->and(A::noticeCount(null, 'task_expired'))->toBe($fresh->cancel_reason === TaskCancelReason::Expired ? 1 : 0);
    W::assertLedgerClean();
})->repeat(3);

it('either assigns or expires a task whose deadline falls between an accept and the expiry job, never both', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask(T::poster(1000));
        $deadline = now()->addHour()->startOfSecond();
        DB::table('tasks')->where('id', $task->id)->update(['deadline_at' => $deadline]);
        // The accept's frozen clock makes the poster look idle, so TouchLastActive's UPDATE of the poster row would queue
        // behind the job's lock before the accept's own FOR UPDATE is sent, hiding the overlap from the measurement.
        DB::table('users')->where('id', $task->poster_id)->update(['last_active_at' => $deadline->copy()->subSecond()]);
        [[, $application]] = A::pendingApplicants($task, 2);

        return [[$task->fresh(), $application], [
            ['accept', AuthFixtures::token($task->poster), $application->ulid, $deadline->copy()->subSecond()->toIso8601String()],
            ['job-expire', '-', '-', $deadline->copy()->addSecond()->toIso8601String()],
        ]];
    }, workReset());

    [$task] = $context;
    $fresh = $task->fresh();
    expect($fresh->status)->toBeIn([TaskStatus::Assigned, TaskStatus::Cancelled]);

    if ($fresh->status === TaskStatus::Assigned) {
        expect($results[0]['status'])->toBe(200)
            ->and(T::ledgerGroups($task, 'refund'))->toBe(0)
            ->and(A::noticeCount(null, 'task_expired'))->toBe(0);
    } else {
        expect($fresh->cancel_reason)->toBe(TaskCancelReason::Expired)
            ->and($results[0]['status'])->toBe(409)
            ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
            ->and($fresh->worker_id)->toBeNull();
    }

    A::assertInvariants($task);
    W::assertLedgerClean();
})->repeat(3);

it('bumps the version once and tells the poster once when the worker starts twice at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair();
        $task = W::assigned($poster, $worker);
        [$lat, $lng] = W::nearPin(40);
        $token = AuthFixtures::token($worker);
        $body = workBody(['lat' => $lat, 'lng' => $lng]);

        return [[$task, $poster], [['start', $token, $task->ulid, $body], ['start', $token, $task->ulid, $body]]];
    }, workReset());

    [$task, $poster] = $context;
    expect(workOutcomes($results))->toBe(['200' => 2])
        ->and($task->fresh()->status)->toBe(TaskStatus::InProgress)
        ->and($task->fresh()->version)->toBe($task->version + 1)
        ->and(A::noticeCount($poster, 'task_started'))->toBe(1)
        ->and(DB::table('chat_messages')->where('task_id', $task->id)->where('type', 'system')->count())->toBe(1);
    assertWorkInvariants($task);
})->repeat(2);

it('lets exactly one of a start and the worker dropping out win', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $worker = A::worker();
        [$task] = A::assigned($poster, $worker, ['proof_photos_required' => false]);
        $token = AuthFixtures::token($worker);

        return [[$task, $worker], [['start', $token, $task->ulid, workBody([])], ['withdraw-task', $token, $task->ulid]]];
    }, workReset());

    [$task, $worker] = $context;
    $fresh = $task->fresh();

    if ($fresh->status === TaskStatus::InProgress) {
        expect($results[0]['status'])->toBe(200)
            ->and($results[1]['ok'])->toBeFalse()
            ->and($fresh->worker_id)->toBe($worker->id)
            ->and(TaskReleasedWorker::query()->where('task_id', $task->id)->count())->toBe(0);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Open)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['ok'])->toBeFalse()
            ->and($fresh->worker_id)->toBeNull()
            ->and($fresh->started_at)->toBeNull();
    }

    expect($fresh->version)->toBe($task->version + 1);
    A::assertInvariants($task);
    W::assertLedgerClean();
})->repeat(3);

it('stamps the proof once and tells the poster once when the worker submits twice at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair();
        $task = W::started($poster, $worker);
        $token = AuthFixtures::token($worker);

        return [[$task, $poster], [['proof', $token, $task->ulid, workBody(['note' => 'Tapos na po'])], ['proof', $token, $task->ulid, workBody(['note' => 'Tapos na po'])]]];
    }, workReset());

    [$task, $poster] = $context;
    expect(workOutcomes($results))->toBe(['200' => 2])
        ->and($task->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($task->fresh()->version)->toBe($task->version + 1)
        ->and(A::noticeCount($poster, 'proof_submitted'))->toBe(1);
    assertWorkInvariants($task);
})->repeat(2);

it('sends each pick reminder once when two reminder jobs run at once', function () {
    [$task] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        A::pendingApplicants($task, 2);
        DB::table('tasks')->where('id', $task->id)->update(['first_applicant_at' => now()->subHours(25), 'deadline_at' => now()->addHours(5)]);

        return [$task->fresh(), [['job-pick-reminders', '-', '-'], ['job-pick-reminders', '-', '-']]];
    }, workReset());

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(2)
        ->and($task->fresh()->version)->toBe($task->version);
})->repeat(2);

it('sends the auto-release warning once when two warning jobs run at once', function () {
    [$task] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair();
        $task = W::proofSubmitted($poster, $worker);
        DB::table('tasks')->where('id', $task->id)->update(['auto_release_at' => now()->addMinutes(100)]);

        return [$task->fresh(), [['job-auto-release-warnings', '-', '-'], ['job-auto-release-warnings', '-', '-']]];
    }, workReset());

    expect(A::noticeCount($task->poster_id, 'auto_release_soon'))->toBe(1)
        ->and($task->fresh()->version)->toBe($task->version);
})->repeat(2);

it('completes two cross-role tasks confirmed at once without a deadlock', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $a = T::poster(1000);
        $b = T::poster(1000);
        A::setStanding($a, 90);
        A::setStanding($b, 90);
        $t1 = W::proofSubmitted($a->fresh(), $b->fresh());
        $t2 = W::proofSubmitted($b->fresh(), $a->fresh());

        return [[$a, $b, $t1, $t2], [['confirm', AuthFixtures::token($a), $t1->ulid], ['confirm', AuthFixtures::token($b), $t2->ulid]]];
    }, workReset());

    [$a, $b, $t1, $t2] = $context;
    expect(workOutcomes($results))->toBe(['200' => 2])
        ->and(A::standing($a))->toBe(94)
        ->and(A::standing($b))->toBe(94)
        ->and((int) W::stats($a)->tasks_done)->toBe(1)
        ->and((int) W::stats($b)->tasks_done)->toBe(1)
        ->and($t1->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($t2->fresh()->status)->toBe(TaskStatus::Completed);
    assertWorkInvariants($t1);
    assertWorkInvariants($t2);
})->repeat(3);

it('stores both of two chat messages sent from both sides at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = W::pair();
        $task = W::assigned($poster, $worker);

        return [[$task, $poster, $worker], [
            ['chat-message', AuthFixtures::token($poster), $task->ulid, workBody(['body' => 'Andito na ako'])],
            ['chat-message', AuthFixtures::token($worker), $task->ulid, workBody(['body' => 'Papunta na po'])],
        ]];
    }, workReset());

    [$task, $poster, $worker] = $context;
    $ulids = DB::table('chat_messages')->where('task_id', $task->id)->pluck('ulid')->all();
    expect(workOutcomes($results))->toBe(['201' => 2])
        ->and($ulids)->toHaveCount(2)
        ->and(array_unique($ulids))->toHaveCount(2)
        ->and(app(ChatService::class)->unreadCount($poster, $task->fresh()))->toBe(1)
        ->and(app(ChatService::class)->unreadCount($worker, $task->fresh()))->toBe(1);
})->repeat(2);
