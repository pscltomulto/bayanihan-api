<?php

use App\Enums\StandingReason;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\StandingService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::boot());

function standingPenalise(User $user, StandingReason $reason = StandingReason::WorkerDropout, ?Task $task = null): int
{
    return DB::transaction(fn () => app(StandingService::class)->penalise($user->id, $reason, $task));
}

function standingReward(User $user): int
{
    return DB::transaction(fn () => app(StandingService::class)->reward($user->id));
}

/**
 * @return list<int> the standing of every standing_lowered notice of the user
 */
function loweredValues(User $user): array
{
    return A::notices($user, 'standing_lowered')->map(fn (array $notice) => $notice['data']['standing'])->sort()->values()->all();
}

// --- penalise ---------------------------------------------------------------------------

it('lowers standing by 10 each time down to 0 and never below, returning the new value', function () {
    $user = A::worker();

    $returned = array_map(fn () => standingPenalise($user), range(1, 12));

    expect($returned)->toBe([90, 80, 70, 60, 50, 40, 30, 20, 10, 0, 0, 0])
        ->and(A::standing($user))->toBe(0);
});

it('floors at 0 from 5 without an unsigned underflow, and from 0', function (int $start) {
    $user = A::worker(standing: $start);

    expect(standingPenalise($user))->toBe(0)
        ->and(A::standing($user))->toBe(0);
})->with([5, 9, 10, 0]);

it('sends one standing_lowered notice per penalty carrying the new value, also at 0', function () {
    $user = A::worker(standing: 20);

    standingPenalise($user);
    standingPenalise($user);
    standingPenalise($user);

    expect(A::noticeCount($user, 'standing_lowered'))->toBe(3)
        ->and(loweredValues($user))->toBe([0, 0, 10]);
});

it('puts the reason and the task ulid in the notice', function () {
    $user = A::worker();
    $task = T::task(T::poster(0));

    standingPenalise($user, StandingReason::PosterCancelled, $task);

    $data = A::notices($user, 'standing_lowered')->sole()['data'];
    expect(array_keys($data))->toEqualCanonicalizing(A::STANDING_NOTICE_KEYS)
        ->and($data['reason'])->toBe('poster_cancelled')
        ->and($data['task_ulid'])->toBe($task->ulid)
        ->and($data['standing'])->toBe(90);
});

it('leaves the task ulid of the notice null when no task is given', function () {
    $user = A::worker();

    standingPenalise($user);

    expect(A::notices($user, 'standing_lowered')->sole()['data']['task_ulid'])->toBeNull();
});

it('changes only the penalised user', function () {
    $user = A::worker();
    $other = A::worker();

    standingPenalise($user);

    expect(A::standing($other))->toBe(100)
        ->and(A::noticeCount($other))->toBe(0);
});

it('never touches a wallet or the ledger', function () {
    $user = A::worker();
    $before = W::state();

    standingPenalise($user);
    standingReward($user);

    expect(W::state())->toBe($before);
});

it('sends the notice only after the surrounding transaction commits', function () {
    $user = A::worker();

    DB::transaction(function () use ($user) {
        app(StandingService::class)->penalise($user->id, StandingReason::WorkerDropout);
        expect(A::noticeCount($user))->toBe(0);
    });

    expect(A::noticeCount($user, 'standing_lowered'))->toBe(1);
});

it('keeps the standing, sends nothing and refreshes no band when the transaction rolls back', function () {
    $user = A::worker(standing: 80);
    $task = T::task($user, ['standing_band' => 2]);

    try {
        DB::transaction(function () use ($user) {
            app(StandingService::class)->penalise($user->id, StandingReason::WorkerDropout);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(A::standing($user))->toBe(80)
        ->and(A::noticeCount($user))->toBe(0)
        ->and($task->fresh()->standing_band)->toBe(2);
});

// --- reward -----------------------------------------------------------------------------

it('raises standing by 2 up to 100 and never above, returning the new value', function () {
    $user = A::worker(standing: 95);

    $returned = array_map(fn () => standingReward($user), range(1, 5));

    expect($returned)->toBe([97, 99, 100, 100, 100])
        ->and(A::standing($user))->toBe(100);
});

it('sends no notice when standing is raised', function () {
    $user = A::worker(standing: 60);

    standingReward($user);

    expect(A::noticeCount($user))->toBe(0);
});

it('does not raise standing when the transaction rolls back', function () {
    $user = A::worker(standing: 60);

    try {
        DB::transaction(function () use ($user) {
            app(StandingService::class)->reward($user->id);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(A::standing($user))->toBe(60);
});

it('brings 70 back to 80 with five rewards and moves the open task back to band 2', function () {
    $user = A::worker(standing: 70);
    $task = A::task($user);
    expect($task->standing_band)->toBe(1);

    foreach (range(1, 4) as $i) {
        standingReward($user);
    }
    expect($task->fresh()->standing_band)->toBe(1);
    standingReward($user);

    expect(A::standing($user))->toBe(80)
        ->and($task->fresh()->standing_band)->toBe(2);
});

// --- refreshTaskBands -------------------------------------------------------------------

it('moves the open and assigned tasks to the new band after a penalty commits and leaves finished tasks alone', function () {
    $poster = A::worker(standing: 80);
    $open = T::task($poster, ['standing_band' => 2]);
    $assigned = T::assignedTask($poster, T::viewer());
    $assigned->forceFill(['standing_band' => 2])->save();
    $completed = T::task($poster, ['status' => TaskStatus::Completed, 'worker_id' => T::viewer()->id, 'standing_band' => 2]);
    $cancelled = T::task($poster, ['status' => TaskStatus::Cancelled, 'standing_band' => 2]);
    $deleted = T::task($poster, ['standing_band' => 2]);
    $deleted->delete();
    $otherPoster = A::worker(standing: 80);
    $others = T::task($otherPoster, ['standing_band' => 2]);

    standingPenalise($poster);

    expect(A::standing($poster))->toBe(70)
        ->and($open->fresh()->standing_band)->toBe(1)
        ->and($assigned->fresh()->standing_band)->toBe(1)
        ->and($completed->fresh()->standing_band)->toBe(2)
        ->and($cancelled->fresh()->standing_band)->toBe(2)
        ->and(Task::withTrashed()->find($deleted->id)->standing_band)->toBe(2)
        ->and($others->fresh()->standing_band)->toBe(2);
});

it('does not change a band while the standing stays inside it', function () {
    $poster = A::worker(standing: 100);
    $task = T::task($poster, ['standing_band' => 2]);

    standingPenalise($poster);

    expect(A::standing($poster))->toBe(90)
        ->and($task->fresh()->standing_band)->toBe(2);
});

it('moves a task to band 0 below 50', function () {
    $poster = A::worker(standing: 50);
    $task = A::task($poster);

    standingPenalise($poster);

    expect($task->fresh()->standing_band)->toBe(0);
});

it('reads the standing itself, so refreshTaskBands repairs a stale band and returns the rows it changed', function () {
    $poster = A::worker(standing: 100);
    $stale = T::task($poster, ['standing_band' => 0]);
    $fine = T::task($poster, ['standing_band' => 2]);
    DB::table('user_stats')->where('user_id', $poster->id)->update(['standing' => 65]);

    $changed = app(StandingService::class)->refreshTaskBands($poster->id);

    expect($changed)->toBe(2)
        ->and($stale->fresh()->standing_band)->toBe(1)
        ->and($fine->fresh()->standing_band)->toBe(1);
});

it('leaves bands alone when refreshTaskBands runs for a user whose tasks are already right', function () {
    $poster = A::worker(standing: 85);
    $task = A::task($poster);

    app(StandingService::class)->refreshTaskBands($poster->id);
    app(StandingService::class)->refreshTaskBands($poster->id);

    expect($task->fresh()->standing_band)->toBe(2);
    A::assertStandingInvariants();
});

it('computes the same band in SQL as in PHP at every boundary (code LOW-8)', function (int $standing) {
    $user = A::worker(standing: $standing);
    [$sql, $bindings] = StandingService::bandSql('user_stats.standing');

    $band = DB::table('user_stats')->where('user_id', $user->id)->selectRaw("{$sql} AS band", $bindings)->value('band');

    expect((int) $band)->toBe(StandingService::band($standing));
})->with([0, 49, 50, 79, 80, 100]);
