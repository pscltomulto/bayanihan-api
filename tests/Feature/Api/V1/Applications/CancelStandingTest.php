<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

it('costs nothing to cancel a task nobody applied to and that was never reopened', function () {
    $task = A::lockedTask();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
});

it('lowers the poster by 10 and notifies them when a pending application exists', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1);

    T::cancel($task->poster, $task)->assertOk();

    $notices = A::notices($task->poster, 'standing_lowered');
    expect(A::standing($task->poster))->toBe(90)
        ->and($notices)->toHaveCount(1)
        ->and(array_keys($notices->sole()['data']))->toEqualCanonicalizing(A::STANDING_NOTICE_KEYS)
        ->and($notices->sole()['data']['reason'])->toBe('poster_cancelled')
        ->and($notices->sole()['data']['task_ulid'])->toBe($task->ulid)
        ->and($notices->sole()['data']['standing'])->toBe(90)
        ->and($notices->sole()['data']['body'])->toBe('You cancelled a task people had applied to. Your standing is now 90 of 100.');
});

it('counts an application of any status: withdrawn, released, expired and not_selected cost 10 too (:dataset)', function (ApplicationStatus $status) {
    $task = A::lockedTask();
    A::application($task, A::worker(), ['status' => $status, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
})->with([ApplicationStatus::Withdrawn, ApplicationStatus::Released, ApplicationStatus::Expired, ApplicationStatus::NotSelected]);

it('costs 10 to cancel a reopened task with no application left', function () {
    $task = A::lockedTask(attributes: ['reopen_count' => 1]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1);
});

it('costs 10 once however many applications there are', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 4);
    A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1);
});

it('costs 10 for a held task with an application', function () {
    $task = A::lockedTask(attributes: ['moderation' => TaskModeration::Held]);
    A::pendingApplicants($task, 1);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
});

it('penalises nothing on a replayed cancel: no second penalty and no second notice', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1);
    T::cancel($task->poster, $task)->assertOk();

    T::cancel($task->poster, $task)->assertOk();
    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1);
});

it('penalises nothing when the cancel is refused (:dataset)', function (TaskStatus $status) {
    $task = A::lockedTask(attributes: ['status' => $status, 'worker_id' => T::viewer()->id]);
    A::application($task, A::worker(), ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertStatus(409);

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
})->with([TaskStatus::Assigned, TaskStatus::InProgress]);

it('floors the standing at 0 and still notifies', function () {
    $poster = T::poster(1000);
    A::setStanding($poster, 5);
    $task = A::lockedTask($poster);
    A::pendingApplicants($task, 1);

    T::cancel($poster, $task)->assertOk();

    expect(A::standing($poster))->toBe(0)
        ->and(A::notices($poster, 'standing_lowered')->sole()['data']['standing'])->toBe(0);
});

it('moves the poster other open tasks to the new band after commit, and the feed order follows', function () {
    $poster = T::poster(2000);
    A::setStanding($poster, 80);
    $cancelled = A::lockedTask($poster);
    $kept = A::lockedTask($poster, 300, ['created_at' => now()->subMinute()]);
    $steady = A::task(A::worker(), ['created_at' => now()->subDay()]);
    A::pendingApplicants($cancelled, 1);
    $feed = fn () => array_column(T::get(T::viewer(), '/api/v1/tasks', ['sort' => 'newest'])->assertOk()->json('data'), 'ulid');
    expect($feed())->toBe([$cancelled->ulid, $kept->ulid, $steady->ulid]);

    T::cancel($poster, $cancelled)->assertOk();

    expect(A::standing($poster))->toBe(70)
        ->and($kept->fresh()->standing_band)->toBe(1)
        ->and($feed())->toBe([$steady->ulid, $kept->ulid]);
    A::assertStandingInvariants();
});

it('still refunds the whole escrow in one balanced group alongside the penalty, with ledger:check clean', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 2);

    T::cancel($task->poster, $task)->assertOk();

    expect(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(T::ledgerLegs($task, 'refund'))->toBe([[$task->poster_id, 'locked', -300], [$task->poster_id, 'available', 300]])
        ->and(A::standing($task->poster))->toBe(90);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('commits the penalty and the refund together: a failing refund leaves the standing, the applications and the task as they were', function () {
    $task = A::lockedTask();
    [[, $application]] = A::pendingApplicants($task, 1);
    $state = W::state();
    DB::beforeExecuting(function (string $sql) {
        if (str_contains(strtolower($sql), 'insert into `ledger_entries`')) {
            throw new RuntimeException('simulated ledger failure');
        }
    });

    T::cancel($task->poster, $task)->assertStatus(500);

    expect(A::standing($task->poster))->toBe(100)
        ->and($application->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($task->fresh()->status)->toBe(TaskStatus::Open)
        ->and(W::state())->toBe($state)
        ->and(A::noticeCount())->toBe(0);
});

it('does not touch the applicants standing and leaves a poster with no applications unpenalised on a second task', function () {
    $poster = T::poster(2000);
    $withApplicants = A::lockedTask($poster);
    [[$worker]] = A::pendingApplicants($withApplicants, 1);
    $empty = A::lockedTask($poster);

    T::cancel($poster, $withApplicants)->assertOk();
    T::cancel($poster, $empty)->assertOk();

    expect(A::standing($poster))->toBe(90)
        ->and(A::standing($worker))->toBe(100)
        ->and(User::query()->count())->toBeGreaterThan(2)
        ->and(Application::query()->where('status', ApplicationStatus::Expired)->count())->toBe(1);
});
