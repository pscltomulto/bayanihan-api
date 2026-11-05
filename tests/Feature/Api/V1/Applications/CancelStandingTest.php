<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/*
| Owner rule 2026-10-29: only pending and not_selected applications count, a
| cancel within an hour of every counted application is free unless the poster
| starred or asked any applicant, and a reopen alone never costs the poster.
| Applications that should count are therefore made two hours old.
*/

/**
 * @return array<string, mixed>
 */
function settled(): array
{
    return ['created_at' => now()->subHours(2)];
}

it('costs nothing to cancel a task nobody applied to and that was never reopened', function () {
    $task = A::lockedTask();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
});

it('lowers the poster by 10 and notifies them when a pending application exists', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, settled());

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

it('counts a not_selected application like a pending one', function () {
    $task = A::lockedTask();
    A::application($task, A::worker(), ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()] + settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
});

it('never counts a withdrawn, released or expired application (:dataset)', function (ApplicationStatus $status) {
    $task = A::lockedTask();
    A::application($task, A::worker(), ['status' => $status, 'decided_at' => now()] + settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
})->with([ApplicationStatus::Withdrawn, ApplicationStatus::Released, ApplicationStatus::Expired]);

it('costs nothing to cancel a reopened task with no application left, since a reopen alone never costs the poster', function () {
    $task = A::lockedTask(attributes: ['reopen_count' => 1]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(0);
});

it('costs 10 to cancel a reopened task with a waiting applicant past the grace period', function () {
    $task = A::lockedTask(attributes: ['reopen_count' => 1]);
    A::pendingApplicants($task, 1, settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
});

it('costs nothing when a ghost applicant applied and withdrew', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 1, settled());
    A::withdrawApplication($worker, $application)->assertNoContent();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
});

it('applies the one-hour grace to an untouched applicant (:dataset)', function (int $minutes, int $standing) {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, ['created_at' => now()->subMinutes($minutes)]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe($standing);
})->with([
    'waiting 59 minutes is free' => [59, 100],
    'waiting 61 minutes costs 10' => [61, 90],
]);

it('ends the grace once the poster starred or asked any applicant (:dataset)', function (array $interaction) {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, ['created_at' => now()->subMinutes(10)] + $interaction);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
})->with([
    'starred' => [['shortlisted' => true]],
    'messaged by the poster' => [['poster_questions' => 1]],
]);

it('keeps the grace when only the applicant sent a question', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, ['created_at' => now()->subMinutes(10), 'worker_questions' => 1]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100);
});

it('costs 10 when one counted applicant is past the grace and another is fresh', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, ['created_at' => now()->subMinutes(5)]);
    A::pendingApplicants($task, 1, settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
});

it('costs 10 once however many applications there are', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 4, settled());
    A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1);
});

it('costs 10 for a held task with an application', function () {
    $task = A::lockedTask(attributes: ['moderation' => TaskModeration::Held]);
    A::pendingApplicants($task, 1, settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90);
});

it('penalises nothing on a replayed cancel: no second penalty and no second notice', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 1, settled());
    T::cancel($task->poster, $task)->assertOk();

    T::cancel($task->poster, $task)->assertOk();
    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(90)
        ->and(A::noticeCount($task->poster, 'standing_lowered'))->toBe(1);
});

it('penalises nothing when the cancel is refused (:dataset)', function (TaskStatus $status) {
    // accepted_at now: the Phase 7 no-start cancel is not due yet, so an assigned task still answers 409.
    $task = A::lockedTask(attributes: ['status' => $status, 'worker_id' => T::viewer()->id, 'accepted_at' => now()]);
    A::application($task, A::worker(), ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertStatus(409);

    expect(A::standing($task->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0);
})->with([TaskStatus::Assigned, TaskStatus::InProgress]);

it('floors the standing at 0 and still notifies', function () {
    $poster = T::poster(1000);
    A::setStanding($poster, 5);
    $task = A::lockedTask($poster);
    A::pendingApplicants($task, 1, settled());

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
    A::pendingApplicants($cancelled, 1, settled());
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
    A::pendingApplicants($task, 2, settled());

    T::cancel($task->poster, $task)->assertOk();

    expect(T::ledgerGroups($task, 'refund'))->toBe(1)
        ->and(T::ledgerLegs($task, 'refund'))->toBe([[$task->poster_id, 'locked', -300], [$task->poster_id, 'available', 300]])
        ->and(A::standing($task->poster))->toBe(90);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('commits the penalty and the refund together: a failing refund leaves the standing, the applications and the task as they were', function () {
    $task = A::lockedTask();
    [[, $application]] = A::pendingApplicants($task, 1, settled());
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
    [[$worker]] = A::pendingApplicants($withApplicants, 1, settled());
    $empty = A::lockedTask($poster);

    T::cancel($poster, $withApplicants)->assertOk();
    T::cancel($poster, $empty)->assertOk();

    expect(A::standing($poster))->toBe(90)
        ->and(A::standing($worker))->toBe(100)
        ->and(User::query()->count())->toBeGreaterThan(2)
        ->and(Application::query()->where('status', ApplicationStatus::Expired)->count())->toBe(1);
});

/*
| Owner decisions 2026-10-29, fix round 2: the grace restarts at the reopen,
| only the counted applications can end it, and only active workers count.
*/

it('restarts the grace at the reopen: free 59 minutes after a dropout, 10 after 61 (:dataset)', function (int $minutes, int $standing) {
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task] = A::assigned($poster, $worker, [], 1);
    Application::query()->where('task_id', $task->id)->update(['created_at' => now()->subHours(3)]);
    A::dropout($worker, $task)->assertOk();

    $this->travel($minutes)->minutes();
    T::cancel($poster, $task)->assertOk();

    expect(A::standing($poster))->toBe($standing);
})->with([
    '59 minutes after the reopen' => [59, 100],
    '61 minutes after the reopen' => [61, 90],
]);

it('costs nothing 5 minutes after a dropout', function () {
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task] = A::assigned($poster, $worker, [], 2);
    Application::query()->where('task_id', $task->id)->update(['created_at' => now()->subDay()]);
    A::dropout($worker, $task)->assertOk();

    $this->travel(5)->minutes();
    T::cancel($poster, $task)->assertOk();

    expect(A::standing($poster))->toBe(100);
});

it('keeps the grace when the poster only starred or asked an applicant who no longer counts (:dataset)', function (ApplicationStatus $status) {
    $task = A::lockedTask();
    A::application($task, A::worker(), ['status' => $status, 'decided_at' => now(), 'shortlisted' => true, 'poster_questions' => 2] + settled());
    A::pendingApplicants($task, 1, ['created_at' => now()->subMinutes(10)]);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100);
})->with([ApplicationStatus::Withdrawn, ApplicationStatus::Released, ApplicationStatus::Expired]);

it('does not count an applicant whose account was deleted or suspended (:dataset)', function (string $state) {
    $task = A::lockedTask();
    [[$worker]] = A::pendingApplicants($task, 1, settled());
    $state === 'deleted' ? $worker->delete() : $worker->forceFill(['status' => UserStatus::Suspended])->save();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::standing($task->poster))->toBe(100);
})->with(['deleted', 'suspended']);

/*
| Owner decision 2026-10-29, fix round 3: a star or question given before a
| reopen still ends the grace that the reopen restarts.
*/

it('costs 10 five minutes after a reopen when the poster starred an applicant before the dropout', function () {
    $poster = T::poster(1000);
    $task = A::lockedTask($poster);
    [[$worker, $picked], [, $starred]] = A::pendingApplicants($task, 2);
    A::shortlist($poster, $starred)->assertOk();
    A::accept($poster, $picked)->assertOk();
    A::dropout($worker, $task)->assertOk();

    expect($starred->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($starred->fresh()->shortlisted)->toBeTrue();

    $this->travel(5)->minutes();
    T::cancel($poster, $task)->assertOk();

    expect(A::standing($poster))->toBe(90);
});
