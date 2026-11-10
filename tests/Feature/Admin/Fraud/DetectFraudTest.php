<?php

use App\Jobs\DetectFraud;
use App\Models\Task;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13, Q19, D5: the daily DetectFraud job (queued, scheduled 02:00
| Manila, without overlapping, on one server) and its pair-trading rule.
|
| Contract assumed: App\Jobs\DetectFraud::handle() flags a pair of users who
| completed at least fraud.pair_tasks (3) tasks with each other, either one
| posting, with completed_at within the last fraud.pair_days (30) days: one
| fraud_flags row, kind pair_trading, status open, {user_id, other_user_id}
| = the two users (in either order), details JSON naming the task ulids, a
| unique dedupe_key so a rerun adds nothing. Only completed tasks count. The
| job writes no admin log (it is not a staff action). The fast cash-in →
| cash-out rule ships with Phase 9 and is not tested here.
*/

beforeEach(function () {
    R::boot();
    [$this->ana, $this->ben] = [T::poster(0), T::poster(0)];
});

function fraudCompleted(User $poster, User $worker, int $daysAgo, string $status = 'completed'): Task
{
    return T::task($poster, [
        'status' => $status,
        'worker_id' => $worker->id,
        'applications_open' => false,
        'completed_at' => $status === 'completed' ? now()->subDays($daysAgo) : null,
        'completed_by' => $status === 'completed' ? 'poster' : null,
    ]);
}

function fraudRun(): void
{
    app()->call([new DetectFraud, 'handle']);
}

function fraudFlags(): array
{
    return DB::table('fraud_flags')->orderBy('id')->get()->all();
}

function fraudScheduled(): ?Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === DetectFraud::class);
}

it('flags two users who completed three tasks with each other in 30 days, in both directions', function () {
    $tasks = [fraudCompleted($this->ana, $this->ben, 2), fraudCompleted($this->ben, $this->ana, 10), fraudCompleted($this->ana, $this->ben, 29)];

    fraudRun();

    $flags = fraudFlags();
    expect($flags)->toHaveCount(1)
        ->and($flags[0]->kind)->toBe('pair_trading')
        ->and($flags[0]->status)->toBe('open')
        ->and([(int) $flags[0]->user_id, (int) $flags[0]->other_user_id])->toEqualCanonicalizing([$this->ana->id, $this->ben->id])
        ->and($flags[0]->reviewed_by)->toBeNull()
        ->and(strlen((string) $flags[0]->ulid))->toBe(26);

    foreach ($tasks as $task) {
        expect((string) $flags[0]->details)->toContain($task->ulid);
    }
});

it('ignores a pair with only two completed tasks', function () {
    fraudCompleted($this->ana, $this->ben, 1);
    fraudCompleted($this->ben, $this->ana, 3);

    fraudRun();

    expect(fraudFlags())->toBe([]);
});

it('ignores a task completed 31 days ago', function () {
    fraudCompleted($this->ana, $this->ben, 1);
    fraudCompleted($this->ana, $this->ben, 5);
    fraudCompleted($this->ben, $this->ana, 31);

    fraudRun();

    expect(fraudFlags())->toBe([]);
});

it('counts only completed tasks (:dataset)', function (string $status) {
    fraudCompleted($this->ana, $this->ben, 1);
    fraudCompleted($this->ana, $this->ben, 2);
    fraudCompleted($this->ana, $this->ben, 3, $status);

    fraudRun();

    expect(fraudFlags())->toBe([]);
})->with(['cancelled', 'disputed', 'proof_submitted']);

it('adds no duplicate when it runs again, even after one more task', function () {
    foreach ([1, 2, 3] as $day) {
        fraudCompleted($this->ana, $this->ben, $day);
    }

    fraudRun();
    fraudCompleted($this->ben, $this->ana, 0);
    fraudRun();

    expect(fraudFlags())->toHaveCount(1);
});

it('flags each qualifying pair once and leaves the others alone', function () {
    $cara = T::poster(0);
    foreach ([1, 2, 3] as $day) {
        fraudCompleted($this->ana, $this->ben, $day);
    }
    fraudCompleted($this->ana, $cara, 1);
    fraudCompleted($cara, $this->ana, 2);

    fraudRun();

    $flags = fraudFlags();
    expect($flags)->toHaveCount(1)
        ->and([(int) $flags[0]->user_id, (int) $flags[0]->other_user_id])->toEqualCanonicalizing([$this->ana->id, $this->ben->id]);
});

it('reads the count and the window from the fraud settings', function () {
    W::setSetting('fraud', 'pair_tasks', 2);
    W::setSetting('fraud', 'pair_days', 7);
    $cara = T::poster(0);
    fraudCompleted($this->ana, $this->ben, 1);
    fraudCompleted($this->ben, $this->ana, 6);
    fraudCompleted($this->ana, $cara, 1);
    fraudCompleted($this->ana, $cara, 8);

    fraudRun();

    $flags = fraudFlags();
    expect($flags)->toHaveCount(1)
        ->and([(int) $flags[0]->user_id, (int) $flags[0]->other_user_id])->toEqualCanonicalizing([$this->ana->id, $this->ben->id]);
});

it('writes no admin log and moves no money', function () {
    foreach ([1, 2, 3] as $day) {
        fraudCompleted($this->ana, $this->ben, $day);
    }
    $before = AF::state();

    fraudRun();

    expect(AF::state())->toBe($before);
});

it('is a queued job scheduled daily at 02:00 Manila, without overlapping, on one server', function () {
    $event = fraudScheduled();

    expect(is_subclass_of(DetectFraud::class, ShouldQueue::class))->toBeTrue()
        ->and($event)->not->toBeNull('DetectFraud is not scheduled');
    expect($event->nextRunDate()->setTimezone('Asia/Manila')->format('H:i'))->toBe('02:00')
        ->and($event->nextRunDate(now()->addDay())->diffInHours($event->nextRunDate(now()->addDays(2))))->toEqual(24.0)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
