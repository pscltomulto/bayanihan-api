<?php

use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 12. Separate PHP processes race real requests and real jobs
| (tests/Support/task-op.php), released together by the READY/GO barrier;
| TaskRace::overlapping proves they overlapped. TASK_OP_NOW freezes one
| racer's clock, so two racers can stand on either side of a due time. Every
| race ends with a balanced ledger and the Phase 7 invariants.
*/

beforeEach(fn () => R::boot('tasks.dispute', 'tasks.rating', 'reports.store', 'tasks.cancel-request.store', 'tasks.cancel-request.accept'));

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, int>
 */
function trustOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? (string) $result['status'] : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function trustBody(array $body): string
{
    return base64_encode((string) json_encode($body));
}

function trustReset(): Closure
{
    return fn () => test()->truncateTablesForAllConnections();
}

/**
 * Users whose last_active_at is at the frozen time, so TouchLastActive writes no users row
 * that a racer holding the poster's row lock would make it wait on.
 */
function quietUsers(Carbon $at, User ...$users): void
{
    DB::table('users')->whereIn('id', array_map(fn (User $u) => $u->id, $users))->update(['last_active_at' => $at]);
}

function assertTrustRace(Task $task): void
{
    R::assertTaskTrustInvariants($task);
    W::assertLedgerClean();
}

// --- disputes ---------------------------------------------------------------------

it('either disputes or auto-releases a task whose auto_release_at falls between them, never paying a disputed task', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = W::proofSubmitted($poster, $worker);
        $at = now()->addHour()->startOfSecond();
        DB::table('tasks')->where('id', $task->id)->update(['auto_release_at' => $at]);
        quietUsers($at->copy()->subSecond(), $poster, $worker);

        return [[$task->fresh(), $poster, $worker], [
            ['dispute', AuthFixtures::token($poster), $task->ulid, trustBody(R::disputeBody())],
            ['job-auto-release', '-', '-', $at->copy()->addSecond()->toIso8601String()],
        ], [0 => ['TASK_OP_NOW' => $at->copy()->subSecond()->toIso8601String()]]];
    }, trustReset());

    [$task, $poster, $worker] = $context;
    $fresh = $task->fresh();
    expect($fresh->status)->toBeIn([TaskStatus::Disputed, TaskStatus::Completed]);

    if ($fresh->status === TaskStatus::Disputed) {
        expect($results[0]['status'])->toBe(201)
            ->and(W::settleGroups($fresh))->toBe(0)
            ->and(WF::wallet($poster)->locked)->toBe(300)
            ->and(A::noticeCount(null, 'completed'))->toBe(0)
            ->and(A::noticeCount($worker, 'dispute_opened'))->toBe(1);
    } else {
        expect($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(W::settleGroups($fresh))->toBe(1)
            ->and(DB::table('disputes')->count())->toBe(0)
            ->and(A::noticeCount($worker, 'completed'))->toBe(1)
            ->and(A::noticeCount(null, 'dispute_opened'))->toBe(0);
    }

    assertTrustRace($task);
})->repeat(3);

it('lets exactly one of a dispute and a confirm by the same poster win', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = W::proofSubmitted($poster, $worker);
        $token = AuthFixtures::token($poster);

        return [[$task, $worker], [['dispute', $token, $task->ulid, trustBody(R::disputeBody())], ['confirm', $token, $task->ulid]]];
    }, trustReset());

    [$task, $worker] = $context;
    $fresh = $task->fresh();

    if ($fresh->status === TaskStatus::Disputed) {
        expect(trustOutcomes($results))->toBe(['201' => 1, 'INVALID_TRANSITION' => 1])
            ->and($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and(W::settleGroups($fresh))->toBe(0)
            ->and(WF::wallet($worker)->available)->toBe(0);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Completed)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(W::settleGroups($fresh))->toBe(1)
            ->and(WF::wallet($worker)->available)->toBe(285);
    }

    expect($fresh->version)->toBe($task->version + 1);
    assertTrustRace($task);
})->repeat(3);

it('stores one dispute when the poster sends two at once: 201 and 200, one notice, one count', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = W::proofSubmitted($poster, $worker);
        $token = AuthFixtures::token($poster);
        $body = trustBody(R::disputeBody());

        return [[$task, $poster, $worker], [['dispute', $token, $task->ulid, $body], ['dispute', $token, $task->ulid, $body]]];
    }, trustReset());

    [$task, $poster, $worker] = $context;
    expect(trustOutcomes($results))->toBe(['200' => 1, '201' => 1])
        ->and($results[0]['ulid'])->toBe($results[1]['ulid'])
        ->and(DB::table('disputes')->where('task_id', $task->id)->count())->toBe(1)
        ->and(A::noticeCount($worker, 'dispute_opened'))->toBe(1)
        ->and(R::disputesOpened($poster))->toBe(1)
        ->and($task->fresh()->version)->toBe($task->version + 1);
    assertTrustRace($task);
})->repeat(2);

it('never leaves a released worker on a disputed task when a dispute and the worker dropping out race', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = W::assigned($poster, $worker);

        return [[$task, $worker], [
            ['dispute', AuthFixtures::token($poster), $task->ulid, trustBody(R::disputeBody(['reason' => 'no_show']))],
            ['withdraw-task', AuthFixtures::token($worker), $task->ulid],
        ]];
    }, trustReset());

    [$task, $worker] = $context;
    $fresh = $task->fresh();
    $released = DB::table('task_released_workers')->where('task_id', $task->id)->count();

    if ($fresh->status === TaskStatus::Disputed) {
        expect($results[0]['status'])->toBe(201)
            ->and($results[1]['ok'])->toBeFalse()
            ->and($fresh->worker_id)->toBe($worker->id)
            ->and($released)->toBe(0);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Open)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and($fresh->worker_id)->toBeNull()
            ->and($released)->toBe(1)
            ->and(DB::table('disputes')->count())->toBe(0);
    }

    assertTrustRace($task);
})->repeat(3);

it('always ends disputed when a dispute and the proof race on an in_progress task', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = W::started($poster, $worker);

        return [$task, [
            ['dispute', AuthFixtures::token($poster), $task->ulid, trustBody(R::disputeBody(['reason' => 'not_done']))],
            ['proof', AuthFixtures::token($worker), $task->ulid, trustBody(['note' => 'Tapos na po'])],
        ]];
    }, trustReset());

    $task = $context;
    $fresh = $task->fresh();
    expect($results[0]['status'])->toBe(201)
        ->and($fresh->status)->toBe(TaskStatus::Disputed)
        ->and($fresh->auto_release_at)->toBeNull()
        ->and(W::settleGroups($fresh))->toBe(0);

    if ($results[1]['ok']) {
        expect($fresh->proof_submitted_at)->not->toBeNull()
            ->and($fresh->version)->toBe($task->version + 2);
    } else {
        expect($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and($fresh->proof_submitted_at)->toBeNull()
            ->and($fresh->version)->toBe($task->version + 1);
    }

    assertTrustRace($task);
})->repeat(3);

// --- ratings ----------------------------------------------------------------------

it('stores one rating and counts it once when the same side rates twice at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::completed($poster, $worker, 8);
        $token = AuthFixtures::token($poster);
        $body = trustBody(['stars' => 4, 'comment' => 'Salamat']);

        return [[$task, $worker], [['rate', $token, $task->ulid, $body], ['rate', $token, $task->ulid, $body]]];
    }, trustReset());

    [$task, $worker] = $context;
    expect(trustOutcomes($results))->toBe(['200' => 1, '201' => 1])
        ->and(DB::table('ratings')->where('task_id', $task->id)->count())->toBe(1)
        ->and(R::ratingStats($worker))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4])
        ->and(A::noticeCount($worker, 'rate_reminder'))->toBe(1);
    assertTrustRace($task);
})->repeat(2);

it('reveals both ratings and counts each once when both sides rate at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::completed($poster, $worker);

        return [[$task, $poster, $worker], [
            ['rate', AuthFixtures::token($poster), $task->ulid, trustBody(['stars' => 5])],
            ['rate', AuthFixtures::token($worker), $task->ulid, trustBody(['stars' => 3])],
        ]];
    }, trustReset());

    [$task, $poster, $worker] = $context;
    expect(trustOutcomes($results))->toBe(['201' => 2])
        ->and(DB::table('ratings')->where('task_id', $task->id)->where('visible', true)->count())->toBe(2)
        ->and(R::ratingStats($worker))->toBe(['avg' => '5.0', 'count' => 1, 'sum' => 5])
        ->and(R::ratingStats($poster))->toBe(['avg' => '3.0', 'count' => 1, 'sum' => 3])
        ->and(R::categoryRating($worker))->toBe(['sum' => 5, 'count' => 1])
        ->and(A::noticeCount(null, 'rate_reminder'))->toBe(1);
    assertTrustRace($task);
})->repeat(3);

it('counts each rating once when a rating and the reveal job race on a task due for reveal', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::completed($poster, $worker, 8);
        R::rating($task, $poster, 4);

        return [[$task, $poster, $worker], [
            ['rate', AuthFixtures::token($worker), $task->ulid, trustBody(['stars' => 2])],
            ['job-reveal-ratings', '-', '-'],
        ]];
    }, trustReset());

    [$task, $poster, $worker] = $context;
    expect($results[0]['status'])->toBe(201)
        ->and(DB::table('ratings')->where('task_id', $task->id)->where('visible', true)->count())->toBe(2)
        ->and(R::ratingStats($worker))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4])
        ->and(R::ratingStats($poster))->toBe(['avg' => '2.0', 'count' => 1, 'sum' => 2]);
    assertTrustRace($task);
})->repeat(3);

// --- reports ----------------------------------------------------------------------

it('hides a task with two counted reports when two more ID-verified reporters report at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask(T::poster(1000));
        R::reportRow(A::worker(2), 'task', $task->id, $task->poster_id);
        R::reportRow(A::worker(2), 'task', $task->id, $task->poster_id);
        DB::table('tasks')->where('id', $task->id)->update(['report_count' => 2]);
        DB::table('user_stats')->where('user_id', $task->poster_id)->update(['reports_received' => 2]);

        return [$task->fresh(), [
            ['report', AuthFixtures::token(A::worker(2)), trustBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
            ['report', AuthFixtures::token(A::worker(2)), trustBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
        ]];
    }, trustReset());

    $task = $context;
    expect(trustOutcomes($results))->toBe(['201' => 2])
        ->and((int) $task->fresh()->report_count)->toBe(4)
        ->and($task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and($task->fresh()->version)->toBe($task->version)
        ->and(R::reportsReceived($task->poster))->toBe(4);
    assertTrustRace($task);
})->repeat(2);

it('hides a task on three first reports sent at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask(T::poster(1000));
        $body = trustBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'spam']);

        return [$task, [
            ['report', AuthFixtures::token(A::worker(2)), $body],
            ['report', AuthFixtures::token(A::worker(2)), $body],
            ['report', AuthFixtures::token(A::worker(2)), $body],
        ]];
    }, trustReset());

    $task = $context;
    expect(trustOutcomes($results))->toBe(['201' => 3])
        ->and((int) $task->fresh()->report_count)->toBe(3)
        ->and($task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and(R::reportsReceived($task->poster))->toBe(3);
    assertTrustRace($task);
})->repeat(2);

it('stores one report and counts it once when the same reporter reports a task twice at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::lockedTask(T::poster(1000));
        $token = AuthFixtures::token(A::worker());
        $body = trustBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'fake']);

        return [$task, [['report', $token, $body], ['report', $token, $body]]];
    }, trustReset());

    $task = $context;
    expect(trustOutcomes($results))->toBe(['200' => 1, '201' => 1])
        ->and(DB::table('reports')->count())->toBe(1)
        ->and((int) $task->fresh()->report_count)->toBe(1)
        ->and(R::reportsReceived($task->poster))->toBe(1);
    assertTrustRace($task);
})->repeat(2);

// --- post-pick cancels ------------------------------------------------------------

it('lets exactly one of a no-start cancel and a start at the due time win, never refunding a started task', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $due = now()->addHour()->startOfSecond();
        $task = R::acceptedAgo($poster, $worker, 0, now()->addDays(5));
        DB::table('tasks')->where('id', $task->id)->update(['accepted_at' => $due->copy()->subHours(48)]);
        quietUsers($due->copy()->subSecond(), $poster, $worker);
        [$lat, $lng] = W::nearPin(40);

        return [[$task->fresh(), $poster, $worker], [
            ['cancel', AuthFixtures::token($poster), $task->ulid],
            ['start', AuthFixtures::token($worker), $task->ulid, trustBody(['lat' => $lat, 'lng' => $lng])],
        ], [
            0 => ['TASK_OP_NOW' => $due->copy()->addSecond()->toIso8601String()],
            1 => ['TASK_OP_NOW' => $due->copy()->subSecond()->toIso8601String()],
        ]];
    }, trustReset());

    [$task, $poster, $worker] = $context;
    $fresh = $task->fresh();

    if ($fresh->status === TaskStatus::Cancelled) {
        expect($results[0]['status'])->toBe(200)
            ->and($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and($fresh->cancel_reason)->toBe(TaskCancelReason::NoStart)
            ->and($fresh->started_at)->toBeNull()
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(1);
    } else {
        expect($fresh->status)->toBe(TaskStatus::InProgress)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(0);
    }

    expect($fresh->version)->toBe($task->version + 1)
        ->and(A::standing($poster))->toBe(100)
        ->and(A::standing($worker))->toBe(100);
    assertTrustRace($task);
})->repeat(3);

it('lets exactly one of a mutual-cancel accept and a start by the worker win', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::acceptedAgo($poster, $worker, 1);
        DB::table('tasks')->where('id', $task->id)->update(['cancel_requested_by' => $poster->id, 'cancel_requested_at' => now()]);
        quietUsers(now(), $poster, $worker);
        $token = AuthFixtures::token($worker);
        [$lat, $lng] = W::nearPin(40);

        return [[$task->fresh(), $poster], [['cancel-accept', $token, $task->ulid], ['start', $token, $task->ulid, trustBody(['lat' => $lat, 'lng' => $lng])]]];
    }, trustReset());

    [$task, $poster] = $context;
    $fresh = $task->fresh();

    if ($fresh->status === TaskStatus::Cancelled) {
        expect($results[0]['status'])->toBe(200)
            ->and($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and($fresh->cancel_reason)->toBe(TaskCancelReason::Mutual)
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(1)
            ->and(A::standing($poster))->toBe(90);
    } else {
        expect($fresh->status)->toBe(TaskStatus::InProgress)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and($fresh->cancel_requested_by)->toBeNull()
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(0)
            ->and(A::standing($poster))->toBe(100);
    }

    expect($fresh->version)->toBe($task->version + 1);
    assertTrustRace($task);
})->repeat(3);

it('refunds once when the poster accepts the worker\'s cancel request and cancels for no start at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::acceptedAgo($poster, $worker, 49);
        DB::table('tasks')->where('id', $task->id)->update(['cancel_requested_by' => $worker->id, 'cancel_requested_at' => now()]);
        quietUsers(now(), $poster, $worker);
        $token = AuthFixtures::token($poster);

        return [[$task->fresh(), $poster], [['cancel-accept', $token, $task->ulid], ['cancel', $token, $task->ulid]]];
    }, trustReset());

    [$task, $poster] = $context;
    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBeIn([TaskCancelReason::Mutual, TaskCancelReason::NoStart])
        ->and(T::ledgerGroups($fresh, 'refund'))->toBe(1)
        ->and(trustOutcomes($results))->toBe(['200' => 1, 'INVALID_TRANSITION' => 1])
        ->and(A::standing($poster))->toBe($fresh->cancel_reason === TaskCancelReason::Mutual ? 90 : 100)
        ->and($fresh->version)->toBe($task->version + 1)
        ->and($fresh->cancel_requested_by)->toBeNull();
    assertTrustRace($task);
})->repeat(3);

it('settles both when the same poster accepts a mutual cancel on one task and confirms another at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair(50);
        $other = A::worker();
        $cancelled = R::acceptedAgo($poster, $worker, 1);
        DB::table('tasks')->where('id', $cancelled->id)->update(['cancel_requested_by' => $worker->id, 'cancel_requested_at' => now()]);
        $confirmed = W::proofSubmitted($poster, $other);
        quietUsers(now(), $poster, $worker, $other);
        $token = AuthFixtures::token($poster);

        return [[$cancelled->fresh(), $confirmed->fresh(), $poster, $other], [
            ['cancel-accept', $token, $cancelled->ulid],
            ['confirm', $token, $confirmed->ulid],
        ]];
    }, trustReset());

    [$cancelled, $confirmed, $poster, $other] = $context;
    expect(trustOutcomes($results))->toBe(['200' => 2])
        ->and($cancelled->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($cancelled->fresh()->cancel_reason)->toBe(TaskCancelReason::Mutual)
        ->and(T::ledgerGroups($cancelled->fresh(), 'refund'))->toBe(1)
        ->and($confirmed->fresh()->status)->toBe(TaskStatus::Completed)
        ->and(W::settleGroups($confirmed->fresh()))->toBe(1)
        ->and(WF::wallet($other)->available)->toBe(285)
        ->and(WF::wallet($poster)->locked)->toBe(0)
        ->and(A::standing($poster))->toBe(42);
    assertTrustRace($cancelled);
    assertTrustRace($confirmed);
})->repeat(3);

it('lets exactly one of a dispute and a no-start cancel win, never refunding a disputed task', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$poster, $worker] = R::pair();
        $task = R::acceptedAgo($poster, $worker, 49);
        quietUsers(now(), $poster, $worker);
        $token = AuthFixtures::token($poster);

        return [[$task->fresh(), $poster], [
            ['dispute', $token, $task->ulid, trustBody(R::disputeBody(['reason' => 'no_show']))],
            ['cancel', $token, $task->ulid],
        ]];
    }, trustReset());

    [$task, $poster] = $context;
    $fresh = $task->fresh();

    if ($fresh->status === TaskStatus::Disputed) {
        expect($results[0]['status'])->toBe(201)
            ->and($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(0)
            ->and(WF::wallet($poster)->locked)->toBe(300);
    } else {
        expect($fresh->status)->toBe(TaskStatus::Cancelled)
            ->and($fresh->cancel_reason)->toBe(TaskCancelReason::NoStart)
            ->and($results[1]['status'])->toBe(200)
            ->and($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(T::ledgerGroups($fresh, 'refund'))->toBe(1)
            ->and(DB::table('disputes')->count())->toBe(0);
    }

    expect($fresh->version)->toBe($task->version + 1);
    assertTrustRace($task);
})->repeat(3);
