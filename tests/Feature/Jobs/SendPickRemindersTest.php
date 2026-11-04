<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Jobs\SendPickReminders;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 15 and Q18: pick_reminder to the poster once 24 hours after the
| first applicant and once timers.deadline_reminder_hours (6) before the
| deadline, only while the task is open with a pending applicant. Each is
| stamped by an atomic UPDATE ... IS NULL that never bumps version.
*/

beforeEach(fn () => W::boot());

function runPickReminders(): void
{
    app()->call([new SendPickReminders, 'handle']);
}

/**
 * An open task with $applicants pending applications, the first one $hoursAgo hours ago.
 */
function waitingTask(int $applicants = 8, float $hoursAgo = 24 + 5 / 60, int $deadlineHours = 48): Task
{
    $task = A::task(T::poster(0), ['title' => 'Car wash sa Piapi']);
    A::pendingApplicants($task, $applicants);
    DB::table('tasks')->where('id', $task->id)->update([
        'first_applicant_at' => now()->subMinutes((int) round($hoursAgo * 60)),
        'deadline_at' => now()->addHours($deadlineHours),
    ]);

    return $task->fresh();
}

it('reminds the poster once 24 hours 5 minutes after the first applicant, naming how many applied', function () {
    $task = waitingTask();
    W::devices($task->poster, 1);

    runPickReminders();

    $notices = A::notices($task->poster_id, 'pick_reminder');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['body'])->toBe('8 people applied to "Car wash sa Piapi". Pick one when you\'re ready.')
        ->and($notices[0]['data']['task_ulid'])->toBe($task->ulid)
        ->and(W::pushKinds($task->poster))->toBe(['pick_reminder'])
        ->and(DB::table('tasks')->where('id', $task->id)->value('pick_reminded_at'))->not->toBeNull();
});

it('does not remind 23 hours after the first applicant', function () {
    $task = waitingTask(hoursAgo: 23);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(0);
});

it('does not remind twice', function () {
    $task = waitingTask();

    runPickReminders();
    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(1);
});

it('does not remind when every applicant withdrew', function () {
    $task = waitingTask(2);
    DB::table('applications')->where('task_id', $task->id)->update(['status' => ApplicationStatus::Withdrawn->value]);
    A::recount($task);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(0);
});

it('does not remind about a task that is no longer open (:dataset)', function (TaskStatus $status) {
    $task = waitingTask();
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value, 'deadline_at' => now()->addHours(3)]);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(0);
})->with([TaskStatus::Assigned, TaskStatus::Cancelled]);

it('reminds once when the deadline is 5 hours away and someone applied', function () {
    $task = waitingTask(3, hoursAgo: 2, deadlineHours: 5);

    runPickReminders();

    $notices = A::notices($task->poster_id, 'pick_reminder');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['body'])->toMatch('/^"Car wash sa Piapi" closes in \d+ hours?\. Pick a worker or it will be cancelled and refunded\.$/')
        ->and(DB::table('tasks')->where('id', $task->id)->value('deadline_reminded_at'))->not->toBeNull();
});

it('does not send the deadline reminder 7 hours before the deadline', function () {
    $task = waitingTask(3, hoursAgo: 2, deadlineHours: 7);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(0);
});

it('follows timers.deadline_reminder_hours', function () {
    W::setSetting('timers', 'deadline_reminder_hours', 8);
    $task = waitingTask(3, hoursAgo: 2, deadlineHours: 7);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(1);
});

it('sends both reminders when both are due, then nothing on the next run', function () {
    $task = waitingTask(8, deadlineHours: 5);

    runPickReminders();
    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(2);

    runPickReminders();
    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(2);
});

it('does not send the 24 hour reminder again after a reopen (Q18)', function () {
    $task = waitingTask();
    runPickReminders();
    DB::table('tasks')->where('id', $task->id)->update(['reopen_count' => 1, 'reopened_at' => now(), 'first_applicant_at' => now()->subDays(2)]);

    runPickReminders();

    expect(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(1);
});

it('never bumps the task version', function () {
    $task = waitingTask(8, deadlineHours: 5);

    runPickReminders();

    expect($task->fresh()->version)->toBe($task->version);
});

it('leaves the stamp unset when the reminder cannot be sent, so the next run reminds', function () {
    Exceptions::fake();
    $task = waitingTask();
    $failing = true;
    Event::listen('eloquent.retrieved: '.User::class, function () use (&$failing) {
        if ($failing) {
            throw new RuntimeException('Lost the database connection');
        }
    });

    runPickReminders();

    expect(DB::table('tasks')->where('id', $task->id)->value('pick_reminded_at'))->toBeNull()
        ->and(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(0);
    Exceptions::assertReported(RuntimeException::class);

    $failing = false;
    runPickReminders();

    expect(DB::table('tasks')->where('id', $task->id)->value('pick_reminded_at'))->not->toBeNull()
        ->and(A::noticeCount($task->poster_id, 'pick_reminder'))->toBe(1);
});
