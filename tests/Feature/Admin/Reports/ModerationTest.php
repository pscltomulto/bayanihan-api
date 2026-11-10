<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\AdminUser;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7, Q9, Q16: report outcomes and held tasks. Every action takes a
| reason, locks the task row first and never bumps tasks.version.
|   dismiss  POST /admin/reports/{type}/{targetUlid}/dismiss — every open report
|            on the target → dismissed, action_taken none; log report_dismiss
|            on the target
|   hide     POST /admin/tasks/{ulid}/hide — clean or held → hidden; open
|            reports on the task → actioned, hidden; log task_hide
|   restore  POST /admin/tasks/{ulid}/restore — hidden → clean; open reports
|            on the task → dismissed (the hide count restarts); log task_restore
|   approve  POST /admin/tasks/{ulid}/approve — held → clean; log task_approve
| Warn and suspend from a report screen send report_type + report_target, and
| that target's open reports become actioned with warned / suspended.
| Nobody is notified by a report outcome.
*/

const MOD_REASON = 'Checked the photos and the description.';

beforeEach(function () {
    R::boot();
    [$this->poster, $this->worker] = R::pair();
    $this->task = T::task($this->poster, ['title' => 'Bantay ng tindahan']);
    $this->staff = AF::staff('moderator');
});

function reportOn(Task|User $target, ?User $reporter = null, string $status = 'open', ?string $details = null): Report
{
    $reporter ??= T::poster(0, 2);
    $type = $target instanceof Task ? 'task' : 'user';
    $reported = $target instanceof Task ? $target->poster_id : $target->id;
    $id = R::reportRow($reporter, $type, $target->id, $reported, $status);
    DB::table('reports')->where('id', $id)->update(['details' => $details]);

    return Report::query()->findOrFail($id);
}

function moderate(AdminUser $staff, Task $task, string $action): TestResponse
{
    return AF::post($staff, "/admin/tasks/{$task->ulid}/{$action}", ['reason' => MOD_REASON]);
}

function moderationFeedUlids(User $viewer): array
{
    return array_column(T::get($viewer, '/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG])->assertOk()->json('data'), 'ulid');
}

// --- dismiss --------------------------------------------------------------------------

it('dismisses every open report on a target and logs it once', function () {
    $target = T::poster(0);
    $first = reportOn($target);
    $second = reportOn($target);
    $elsewhere = reportOn($this->task);

    AF::assertFlashSuccess(AF::post($this->staff, "/admin/reports/user/{$target->ulid}/dismiss", ['reason' => MOD_REASON]));

    foreach ([$first, $second] as $report) {
        $report = $report->fresh();
        expect($report->status->value)->toBe('dismissed')
            ->and($report->action_taken?->value)->toBe('none')
            ->and($report->reviewed_by)->toBe($this->staff->id)
            ->and($report->reviewed_at)->not->toBeNull();
    }

    expect($elsewhere->fresh()->status->value)->toBe('open');
    AF::assertLogged($this->staff, 'report_dismiss', $target);
});

it('refuses to dismiss a target with no open report with REPORT_NOT_OPEN', function () {
    $target = T::poster(0);
    reportOn($target, status: 'dismissed');
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, "/admin/reports/user/{$target->ulid}/dismiss", ['reason' => MOD_REASON]), 'REPORT_NOT_OPEN');

    expect(AF::state())->toBe($before);
});

it('refuses to dismiss the reports on a hidden task with TASK_NOT_MODERATABLE, so it never stays hidden with no cause', function () {
    reportOn($this->task);
    reportOn($this->task);
    reportOn($this->task);
    DB::table('tasks')->where('id', $this->task->id)->update(['report_count' => 3, 'moderation' => 'hidden']);
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, "/admin/reports/task/{$this->task->ulid}/dismiss", ['reason' => MOD_REASON]), 'TASK_NOT_MODERATABLE');

    expect(AF::state())->toBe($before)
        ->and($this->task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and(Report::query()->where('reportable_type', 'task')->where('reportable_id', $this->task->id)->where('status', 'open')->count())->toBe(3);
});

it('still dismisses the reports on a held task', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'held']);
    $report = reportOn($this->task);

    AF::assertFlashSuccess(AF::post($this->staff, "/admin/reports/task/{$this->task->ulid}/dismiss", ['reason' => MOD_REASON]));

    expect($report->fresh()->status->value)->toBe('dismissed')
        ->and($this->task->fresh()->moderation)->toBe(TaskModeration::Held);
});

it('needs a reason to dismiss', function () {
    $target = T::poster(0);
    reportOn($target);

    AF::post($this->staff, "/admin/reports/user/{$target->ulid}/dismiss", [])->assertSessionHasErrors('reason');

    AF::assertNotLogged();
});

// --- hide, restore, approve ----------------------------------------------------------

it('hides a clean task, marks its open reports actioned as hidden, keeps the version and logs it', function () {
    $report = reportOn($this->task);
    $version = $this->task->fresh()->version;

    AF::assertFlashSuccess(moderate($this->staff, $this->task, 'hide'));

    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and($this->task->fresh()->version)->toBe($version)
        ->and($report->fresh()->status->value)->toBe('actioned')
        ->and($report->fresh()->action_taken?->value)->toBe('hidden')
        ->and($report->fresh()->reviewed_by)->toBe($this->staff->id);
    AF::assertLogged($this->staff, 'task_hide', $this->task, ['moderation' => 'clean'], ['moderation' => 'hidden']);
});

it('hides a held task (rejecting it)', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'held']);

    AF::assertFlashSuccess(moderate($this->staff, $this->task, 'hide'));

    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Hidden);
    AF::assertLogged($this->staff, 'task_hide', $this->task, ['moderation' => 'held'], ['moderation' => 'hidden']);
});

it('restores a hidden task and dismisses its open reports', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'hidden']);
    $report = reportOn($this->task);
    $version = $this->task->fresh()->version;

    AF::assertFlashSuccess(moderate($this->staff, $this->task, 'restore'));

    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and($this->task->fresh()->version)->toBe($version)
        ->and($report->fresh()->status->value)->toBe('dismissed');
    AF::assertLogged($this->staff, 'task_restore', $this->task, ['moderation' => 'hidden'], ['moderation' => 'clean']);
});

it('approves a held task into the feed', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'held']);
    $viewer = T::viewer();
    expect(moderationFeedUlids($viewer))->not->toContain($this->task->ulid);

    AF::assertFlashSuccess(moderate($this->staff, $this->task, 'approve'));

    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and(moderationFeedUlids($viewer))->toContain($this->task->ulid);
    AF::assertLogged($this->staff, 'task_approve', $this->task, ['moderation' => 'held'], ['moderation' => 'clean']);
});

it('refuses an action the moderation state does not allow with TASK_NOT_MODERATABLE (:dataset)', function (string $from, string $action) {
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => $from]);
    $before = AF::state();

    AF::assertFlashError(moderate($this->staff, $this->task, $action), 'TASK_NOT_MODERATABLE');

    expect(AF::state())->toBe($before);
})->with([
    'hide a hidden task' => ['hidden', 'hide'],
    'restore a clean task' => ['clean', 'restore'],
    'restore a held task' => ['held', 'restore'],
    'approve a clean task' => ['clean', 'approve'],
    'approve a hidden task' => ['hidden', 'approve'],
]);

it('does not re-hide a restored task on the next report; three new ID-verified reporters hide it again', function () {
    foreach (range(1, 3) as $i) {
        reportOn($this->task);
    }
    DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'hidden', 'report_count' => 3]);
    moderate($this->staff, $this->task, 'restore')->assertRedirect();

    R::report(T::poster(0, 2), 'task', $this->task->ulid)->assertCreated();
    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Clean);

    R::report(T::poster(0, 2), 'task', $this->task->ulid)->assertCreated();
    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Clean);

    R::report(T::poster(0, 2), 'task', $this->task->ulid)->assertCreated();
    expect($this->task->fresh()->moderation)->toBe(TaskModeration::Hidden);
});

it('keeps a hidden task away from strangers and working for its parties', function () {
    $task = W::assigned($this->poster, $this->worker);

    moderate(AF::staff('admin'), $task, 'hide')->assertRedirect();

    W::show(T::viewer(), $task)->assertNotFound();
    W::show($this->poster, $task)->assertOk();
    W::show($this->worker, $task)->assertOk();
    expect($task->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('notifies nobody: not the reporters, not the reported user (:dataset)', function (string $action) {
    $reporter = T::poster(0, 2);
    reportOn($this->task, $reporter);
    if ($action === 'restore') {
        DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'hidden']);
    }

    $action === 'dismiss'
        ? AF::post($this->staff, "/admin/reports/task/{$this->task->ulid}/dismiss", ['reason' => MOD_REASON])->assertRedirect()
        : moderate($this->staff, $this->task, $action)->assertRedirect();

    expect(DB::table('notifications')->count())->toBe(0)
        ->and(W::pushes()->count())->toBe(0);
})->with(['dismiss', 'hide', 'restore']);

// --- warn and suspend from a report (Q16) ----------------------------------------------

it('marks the target\'s open reports actioned as warned when warning from a report', function () {
    $target = T::poster(0);
    $report = reportOn($target);
    $other = reportOn(T::poster(0));

    AF::post($this->staff, "/admin/users/{$target->ulid}/warn", ['message' => 'Please keep your messages polite.', 'report_type' => 'user', 'report_target' => $target->ulid])->assertRedirect();

    expect($report->fresh()->status->value)->toBe('actioned')
        ->and($report->fresh()->action_taken?->value)->toBe('warned')
        ->and($other->fresh()->status->value)->toBe('open');
});

it('marks the target\'s open reports actioned as suspended when suspending from a report', function () {
    $target = T::poster(0);
    $report = reportOn($target);

    AF::post(AF::staff('admin'), "/admin/users/{$target->ulid}/suspend", ['reason' => 'Scam messages', 'report_type' => 'user', 'report_target' => $target->ulid])->assertRedirect();

    expect($target->fresh()->status->value)->toBe('suspended')
        ->and($report->fresh()->status->value)->toBe('actioned')
        ->and($report->fresh()->action_taken?->value)->toBe('suspended');
});

it('leaves reports alone when warning outside a report', function () {
    $target = T::poster(0);
    $report = reportOn($target);

    AF::post($this->staff, "/admin/users/{$target->ulid}/warn", ['message' => 'Please keep your messages polite.'])->assertRedirect();

    expect($report->fresh()->status->value)->toBe('open');
});

// --- who may act ------------------------------------------------------------------------

it('lets owner, admin and moderator hide a task (:dataset)', function (string $role) {
    AF::assertFlashSuccess(moderate(AF::staff($role), $this->task, 'hide'));
})->with(AF::ROLES);

it('refuses staff linked to the reported user or to a party of the task (:dataset)', function (string $case) {
    $assigned = W::assigned($this->poster, $this->worker);
    $target = T::poster(0);
    reportOn($target);
    [$linked, $call] = match ($case) {
        'dismiss a report on themselves' => [$target, fn ($s) => AF::post($s, "/admin/reports/user/{$target->ulid}/dismiss", ['reason' => MOD_REASON])],
        'hide a task they posted' => [$this->poster, fn ($s) => moderate($s, $assigned, 'hide')],
        'hide a task they work' => [$this->worker, fn ($s) => moderate($s, $assigned, 'hide')],
    };
    $staff = AF::staff('owner', linked: $linked);
    $before = AF::state();

    AF::assertSelfRefused($call($staff));

    expect(AF::state())->toBe($before);
})->with(['dismiss a report on themselves', 'hide a task they posted', 'hide a task they work']);

it('rolls back the hide, the report changes and the log when the request fails after the log write', function () {
    reportOn($this->task);
    $before = AF::state();
    AF::failAfterLog();

    moderate($this->staff, $this->task, 'hide')->assertStatus(500);

    expect(AF::state())->toBe($before);
});

it('rolls back the dismissal, the restore or the approval and its log when the request fails after the log write (:dataset)', function (string $action) {
    $target = T::poster(0);
    match ($action) {
        'dismiss' => reportOn($target),
        'restore' => [reportOn($this->task), DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'hidden'])],
        'approve' => DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'held']),
    };
    $before = AF::state();
    AF::failAfterLog();

    $response = $action === 'dismiss'
        ? AF::post($this->staff, "/admin/reports/user/{$target->ulid}/dismiss", ['reason' => MOD_REASON])
        : moderate($this->staff, $this->task, $action);

    $response->assertStatus(500);
    expect(AF::state())->toBe($before);
})->with(['dismiss', 'restore', 'approve']);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = AF::state();

    AF::assertRedirectsToSetup(moderate(AF::staff('moderator', twoFactor: false), $this->task, 'hide'));
    AF::assertRedirectsToLogin(moderate(AF::staff('moderator', active: false), $this->task, 'hide'));

    expect(AF::state())->toBe($before);
});

it('refuses staff whose linked account filed an open report on the target or works the reported chat thread, and writes nothing (:dataset)', function (string $case) {
    $own = A::worker();
    $target = T::poster(0);
    $message = W::chat($this->task, $this->poster, 'Ang reported na mensahe', ['worker_id' => $own->id]);

    match ($case) {
        'dismiss a user report they filed', 'warn from a user report they filed' => reportOn($target, $own),
        'hide a task they reported' => reportOn($this->task, $own),
        'restore a task they reported' => [reportOn($this->task, $own), DB::table('tasks')->where('id', $this->task->id)->update(['moderation' => 'hidden'])],
        default => R::reportRow(T::poster(0, 2), 'chat_message', $message->id, $this->poster->id),
    };
    $call = match ($case) {
        'dismiss a user report they filed' => fn ($s) => AF::post($s, "/admin/reports/user/{$target->ulid}/dismiss", ['reason' => MOD_REASON]),
        'warn from a user report they filed' => fn ($s) => AF::post($s, "/admin/users/{$target->ulid}/warn", ['message' => 'Huwag po ulitin.', 'report_type' => 'user', 'report_target' => $target->ulid]),
        'hide a task they reported' => fn ($s) => moderate($s, $this->task, 'hide'),
        'restore a task they reported' => fn ($s) => moderate($s, $this->task, 'restore'),
        'dismiss a message in their thread' => fn ($s) => AF::post($s, "/admin/reports/chat_message/{$message->ulid}/dismiss", ['reason' => MOD_REASON]),
        'warn the sender from a message in their thread' => fn ($s) => AF::post($s, "/admin/users/{$this->poster->ulid}/warn", ['message' => 'Huwag po ulitin.', 'report_type' => 'chat_message', 'report_target' => $message->ulid]),
    };
    $staff = AF::staff('owner', linked: $own);
    $before = AF::state();

    AF::assertSelfRefused($call($staff));

    expect(AF::state())->toBe($before);
})->with([
    'dismiss a user report they filed',
    'warn from a user report they filed',
    'hide a task they reported',
    'restore a task they reported',
    'dismiss a message in their thread',
    'warn the sender from a message in their thread',
]);
