<?php

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

/**
 * @return array{task: Task, worker: User, poster: User}
 */
function standingDropWorld(int $reopenCount = 0, int $workerStanding = 100): array
{
    $poster = T::poster(1000);
    $worker = A::worker(standing: $workerStanding);
    [$task] = A::assigned($poster, $worker, ['reopen_count' => $reopenCount], 1);

    return ['task' => $task, 'worker' => $worker, 'poster' => $poster];
}

it('lowers the worker by 10 on a dropout, notifies the worker once with reason and task, and leaves the poster alone', function () {
    $w = standingDropWorld();

    A::dropout($w['worker'], $w['task'])->assertOk();

    $notices = A::notices($w['worker'], 'standing_lowered');
    expect(A::standing($w['worker']))->toBe(90)
        ->and($notices)->toHaveCount(1)
        ->and(array_keys($notices->sole()['data']))->toEqualCanonicalizing(A::STANDING_NOTICE_KEYS)
        ->and($notices->sole()['data']['reason'])->toBe('worker_dropout')
        ->and($notices->sole()['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and($notices->sole()['data']['standing'])->toBe(90)
        ->and($notices->sole()['data']['body'])->toBe('You dropped out of a task after being picked. Your standing is now 90 of 100.')
        ->and(A::standing($w['poster']))->toBe(100)
        ->and(A::noticeCount($w['poster'], 'standing_lowered'))->toBe(0);
});

it('lowers the worker by 10 on every dropout from different tasks', function () {
    $worker = A::worker();
    $one = standingDropWorld();
    [$first] = A::assigned(T::poster(1000), $worker);
    [$second] = A::assigned(T::poster(1000), $worker);

    A::dropout($worker, $first)->assertOk();
    A::dropout($worker, $second)->assertOk();

    expect(A::standing($worker))->toBe(80)
        ->and(A::dropouts($worker))->toBe(2)
        ->and(A::noticeCount($worker, 'standing_lowered'))->toBe(2)
        ->and(A::standing($one['worker']))->toBe(100);
});

it('lowers the worker by 10 and not the poster on the third dropout, which cancels the task', function () {
    $w = standingDropWorld(reopenCount: 2);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(A::standing($w['worker']))->toBe(90)
        ->and(A::noticeCount($w['worker'], 'standing_lowered'))->toBe(1)
        ->and(A::standing($w['poster']))->toBe(100)
        ->and(A::noticeCount($w['poster'], 'cancelled'))->toBe(1)
        ->and(A::noticeCount($w['poster'], 'standing_lowered'))->toBe(0);
});

it('commits the penalty with the refund: both are there, and the notice carries the new standing', function () {
    $w = standingDropWorld(reopenCount: 2, workerStanding: 70);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(A::standing($w['worker']))->toBe(60)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(A::notices($w['worker'], 'standing_lowered')->sole()['data']['standing'])->toBe(60);
});

it('penalises nothing on a retried withdraw: no second penalty and no second notice', function () {
    $w = standingDropWorld();
    A::dropout($w['worker'], $w['task'])->assertOk();

    A::dropout($w['worker'], $w['task'])->assertOk();
    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(A::standing($w['worker']))->toBe(90)
        ->and(A::noticeCount($w['worker'], 'standing_lowered'))->toBe(1);
});

it('penalises nothing when the dropout is refused (:dataset)', function (TaskStatus $status) {
    $w = standingDropWorld();
    $w['task']->forceFill(['status' => $status])->save();

    A::dropout($w['worker'], $w['task'])->assertStatus(409);

    expect(A::standing($w['worker']))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
})->with([TaskStatus::InProgress, TaskStatus::Completed]);

it('moves the worker own open tasks to the new band after commit', function () {
    $worker = A::worker(standing: 80);
    $own = A::task($worker);
    $poster = T::poster(1000);
    [$task] = A::assigned($poster, $worker);
    expect($own->standing_band)->toBe(2);

    A::dropout($worker, $task)->assertOk();

    expect(A::standing($worker))->toBe(70)
        ->and($own->fresh()->standing_band)->toBe(1);
    A::assertStandingInvariants();
});

it('puts a worker at 5 on 0 and a worker at 0 on 0, and still notifies (:dataset)', function (int $start) {
    $w = standingDropWorld(workerStanding: $start);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(A::standing($w['worker']))->toBe(0)
        ->and(A::notices($w['worker'], 'standing_lowered')->sole()['data']['standing'])->toBe(0);
})->with([5, 0]);

it('moves a worker who falls below 80 out of band 2 for the applicant lists of other tasks', function () {
    $worker = A::worker(standing: 80);
    $other = A::worker();
    $listed = A::task(T::poster(0));
    $mine = A::application($listed, $worker, ['match_score' => 90]);
    $theirs = A::application($listed, $other, ['match_score' => 60]);
    [$task] = A::assigned(T::poster(1000), $worker);
    expect(A::ulids(A::applicants($listed->poster, $listed)))->toBe([$mine->ulid, $theirs->ulid]);

    A::dropout($worker, $task)->assertOk();

    expect(A::ulids(A::applicants($listed->poster, $listed)))->toBe([$theirs->ulid, $mine->ulid]);
});
