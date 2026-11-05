<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use App\Services\LedgerAuditor;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\WalletFixtures as W;

/*
| Separate PHP processes race real requests through the HTTP kernel
| (tests/Support/task-op.php), released together by the READY/GO barrier.
| Overlap is proven by TaskRace::overlapping. Every test ends with a clean
| ledger and the application invariants.
*/

beforeEach(fn () => A::boot());

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, int>
 */
function appOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? (string) $result['status'] : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function appBody(array $overrides = []): string
{
    return base64_encode((string) json_encode(A::applyBody($overrides)));
}

function ledgerRows(): int
{
    return LedgerEntry::query()->count();
}

function assertLedgerClean(): void
{
    expect(app(LedgerAuditor::class)->check())->toBe([]);
}

it('lets one of two accepts of different applications win, with version + 1 once and everyone else not selected', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask();
        $pairs = A::pendingApplicants($task, 3);
        $token = AuthFixtures::token($task->poster);

        return [[$task, $pairs, ledgerRows()], [['accept', $token, $pairs[0][1]->ulid], ['accept', $token, $pairs[1][1]->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $pairs, $rows] = $context;
    $fresh = $task->fresh();
    expect(appOutcomes($results))->toBe(['200' => 1, 'INVALID_TRANSITION' => 1])
        ->and($fresh->status)->toBe(TaskStatus::Assigned)
        ->and($fresh->version)->toBe($task->version + 1)
        ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Accepted)->count())->toBe(1)
        ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::NotSelected)->count())->toBe(2)
        ->and(in_array($fresh->worker_id, [$pairs[0][0]->id, $pairs[1][0]->id], true))->toBeTrue()
        ->and(A::noticeCount(null, 'accepted'))->toBe(1)
        ->and(A::noticeCount(null, 'not_selected'))->toBe(2)
        ->and(ledgerRows())->toBe($rows);
    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(2);

it('answers both of two accepts of the same application with 200, bumps the version once and notifies once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask();
        $pairs = A::pendingApplicants($task, 3);
        $token = AuthFixtures::token($task->poster);

        return [[$task, $pairs], [['accept', $token, $pairs[0][1]->ulid], ['accept', $token, $pairs[0][1]->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task] = $context;
    expect(appOutcomes($results))->toBe(['200' => 2])
        ->and($task->fresh()->version)->toBe($task->version + 1)
        ->and(A::noticeCount(null, 'accepted'))->toBe(1)
        ->and(A::noticeCount(null, 'not_selected'))->toBe(2);
    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(2);

it('lets exactly one of an accept and a cancel succeed, and the poster is penalised once only if the cancel won', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask();
        // Past the owner's one-hour cancel grace (2026-10-29), so a winning cancel costs standing.
        $pairs = A::pendingApplicants($task, 2, ['created_at' => now()->subHours(2)]);
        $token = AuthFixtures::token($task->poster);

        return [[$task, $pairs], [['accept', $token, $pairs[0][1]->ulid], ['cancel', $token, $task->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task] = $context;
    $fresh = $task->fresh();
    // An accept that won leaves an assigned task the cancel may not end alone yet (Phase 7 no-start cancel).
    expect(appOutcomes($results))->toBeIn([['200' => 1, 'INVALID_TRANSITION' => 1], ['200' => 1, 'CANCEL_NEEDS_AGREEMENT' => 1]]);

    if ($fresh->status === TaskStatus::Assigned) {
        expect($results[0]['ok'])->toBeTrue()
            ->and($results[1]['code'])->toBe('CANCEL_NEEDS_AGREEMENT')
            ->and(T::ledgerGroups($task, 'refund'))->toBe(0)
            ->and(A::standing($task->poster))->toBe(100)
            ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Accepted)->count())->toBe(1);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Cancelled)
            ->and($results[1]['ok'])->toBeTrue()
            ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
            ->and(A::standing($task->poster))->toBe(90)
            ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1)
            ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Accepted)->count())->toBe(0)
            ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Expired)->count())->toBe(2);
    }

    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(3);

it('lets exactly one of an accept and the worker withdrawing that application succeed', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask();
        $pairs = A::pendingApplicants($task, 2);

        return [[$task, $pairs], [['accept', AuthFixtures::token($task->poster), $pairs[0][1]->ulid], ['withdraw-application', AuthFixtures::token($pairs[0][0]), $pairs[0][1]->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $pairs] = $context;
    $fresh = $task->fresh();
    $application = $pairs[0][1]->fresh();
    expect(appOutcomes($results))->toBeIn([['200' => 1, 'APPLICATION_NOT_PENDING' => 1], ['204' => 1, 'APPLICATION_NOT_PENDING' => 1]]);

    if ($fresh->status === TaskStatus::Assigned) {
        expect($application->status)->toBe(ApplicationStatus::Accepted);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Open)
            ->and($application->status)->toBe(ApplicationStatus::Withdrawn);
    }

    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(3);

it('leaves no pending application on an assigned task when an accept races a new apply', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask();
        $pairs = A::pendingApplicants($task, 1);
        $newcomer = A::worker();

        return [[$task, $newcomer], [['accept', AuthFixtures::token($task->poster), $pairs[0][1]->ulid], ['apply', AuthFixtures::token($newcomer), $task->ulid, appBody()]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $newcomer] = $context;
    expect($results[0]['status'])->toBe(200)
        ->and($results[1]['ok'] ? $results[1]['status'] : $results[1]['code'])->toBeIn([201, 'APPLICATIONS_CLOSED'])
        ->and($task->fresh()->status)->toBe(TaskStatus::Assigned)
        ->and(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Pending)->count())->toBe(0);

    if ($results[1]['ok']) {
        expect(Application::query()->where('worker_id', $newcomer->id)->value('status'))->toBe(ApplicationStatus::NotSelected);
    } else {
        expect(Application::query()->where('worker_id', $newcomer->id)->count())->toBe(0);
    }

    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(3);

it('lets 2 of 8 applies take the last 2 of 15 slots and answers the other 6 with APPLICATIONS_CLOSED', function () {
    [$task, $results] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        A::pendingApplicants($task, 13);
        $ops = array_map(fn () => ['apply', AuthFixtures::token(A::worker()), $task->ulid, appBody()], range(1, 8));

        return [$task, $ops];
    }, fn () => $this->truncateTablesForAllConnections());

    $fresh = $task->fresh();
    expect(appOutcomes($results))->toBe(['201' => 2, 'APPLICATIONS_CLOSED' => 6])
        ->and($fresh->applicant_count)->toBe(15)
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::Full)
        ->and(Application::query()->where('task_id', $task->id)->count())->toBe(15)
        ->and(A::noticeCount($task->poster_id, 'applications_full'))->toBe(1);
    A::assertInvariants($task);
})->repeat(2);

it('lets 1 of 6 star requests through when 4 of 5 stars are used', function () {
    [$task, $results] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        A::pendingApplicants($task, 4, ['shortlisted' => true]);
        $fresh = A::pendingApplicants($task, 6);
        $token = AuthFixtures::token($task->poster);
        $body = base64_encode(json_encode(['shortlisted' => true]));

        return [$task, array_map(fn (array $pair) => ['shortlist', $token, $pair[1]->ulid, $body], $fresh)];
    }, fn () => $this->truncateTablesForAllConnections());

    expect(appOutcomes($results))->toBe(['200' => 1, 'LIMIT_REACHED' => 5])
        ->and($task->fresh()->shortlist_count)->toBe(5)
        ->and(Application::query()->where('task_id', $task->id)->where('shortlisted', true)->count())->toBe(5);
    A::assertInvariants($task);
})->repeat(2);

it('lets 2 of 4 messages from one side through when 2 of 3 are left, ending with 3 rows from that side', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        $worker = A::worker();
        $application = A::application($task, $worker, ['worker_questions' => 1]);
        DB::table('application_messages')->insert(['application_id' => $application->id, 'sender_id' => $worker->id, 'body' => 'Una', 'created_at' => now()]);
        $token = AuthFixtures::token($worker);
        $body = base64_encode(json_encode(['body' => 'Tanong po']));

        return [[$task, $application, $worker], array_fill(0, 4, ['message', $token, $application->ulid, $body])];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $application, $worker] = $context;
    expect(appOutcomes($results))->toBe(['201' => 2, 'LIMIT_REACHED' => 2])
        ->and($application->fresh()->worker_questions)->toBe(3)
        ->and(DB::table('application_messages')->where('application_id', $application->id)->where('sender_id', $worker->id)->count())->toBe(3);
    A::assertInvariants($task);
})->repeat(2);

it('lets the worker withdraw win over a poster cancel on an assigned task, in either order', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $worker = A::worker();
        [$task] = A::assigned($poster, $worker, [], 1);
        Application::query()->where('task_id', $task->id)->update(['created_at' => now()->subHours(2)]);

        return [[$task, $worker, $poster], [['withdraw-task', AuthFixtures::token($worker), $task->ulid], ['cancel', AuthFixtures::token($poster), $task->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $worker, $poster] = $context;
    $fresh = $task->fresh();
    expect($results[0]['status'])->toBe(200)
        ->and(A::dropouts($worker))->toBe(1)
        ->and(A::standing($worker))->toBe(90)
        ->and(A::noticeCount($worker, 'standing_lowered'))->toBe(1)
        ->and(DB::table('task_released_workers')->where('task_id', $task->id)->count())->toBe(1);

    if ($results[1]['ok']) {
        expect($fresh->status)->toBe(TaskStatus::Cancelled)
            ->and($fresh->cancel_reason?->value)->toBe('poster_cancelled')
            ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
            // Owner rule 2026-10-29: the grace restarts at the reopen the dropout just made.
            ->and(A::standing($poster))->toBe(100);
    } else {
        // The cancel ran first on the assigned task, before the Phase 7 no-start time.
        expect($results[1]['code'])->toBe('CANCEL_NEEDS_AGREEMENT')
            ->and($fresh->status)->toBe(TaskStatus::Open)
            ->and($fresh->worker_id)->toBeNull()
            ->and(T::ledgerGroups($task, 'refund'))->toBe(0)
            ->and(A::standing($poster))->toBe(100);
    }

    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(3);

it('refunds once when two third-dropout retries race', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $worker = A::worker();
        [$task] = A::assigned($poster, $worker, ['reopen_count' => 2], 1);
        $token = AuthFixtures::token($worker);

        return [[$task, $worker, $poster], [['withdraw-task', $token, $task->ulid], ['withdraw-task', $token, $task->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$task, $worker, $poster] = $context;
    expect(appOutcomes($results))->toBe(['200' => 2])
        ->and($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(A::dropouts($worker))->toBe(1)
        ->and(A::standing($worker))->toBe(90)
        ->and(A::standing($poster))->toBe(100)
        ->and(W::wallet($poster)->available)->toBe(1000);
    A::assertInvariants($task);
    assertLedgerClean();
})->repeat(2);

it('starts each concurrency test from truncated tables on the testing database', function () {
    expect(Task::query()->count())->toBe(0)
        ->and(Application::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1);
});
