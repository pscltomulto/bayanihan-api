<?php

use App\Enums\TaskModeration;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7: Admin/Reports/Index (?tab=task|user|chat_message|rating|held,
| default task; prop items — one per target with open reports, oldest open
| report first, {type, target_ulid, count, reasons, oldest_at}; the held tab
| lists held tasks oldest first with target_ulid) and Admin/Reports/Show at
| /admin/reports/{type}/{targetUlid} (props target, reports [{reason,
| reporter_tier, details, status, created_at}], own_account). details reach
| the page as the plain string that was stored.
*/

beforeEach(function () {
    R::boot();
    [$this->poster, $this->worker] = R::pair();
    $this->staff = AF::staff('moderator');
});

it('groups open task reports by target, oldest open report first', function () {
    $newer = T::task($this->poster);
    $older = T::task($this->poster);
    R::reportRow(T::poster(0, 2), 'task', $newer->id, $this->poster->id);
    R::reportRow(T::poster(0, 2), 'task', $newer->id, $this->poster->id);
    $old = R::reportRow(T::poster(0, 2), 'task', $older->id, $this->poster->id);
    DB::table('reports')->where('id', $old)->update(['created_at' => now()->subHours(30)]);
    R::reportRow(T::poster(0, 2), 'task', T::task($this->poster)->id, $this->poster->id, 'dismissed');

    $response = AF::get($this->staff, '/admin/reports?tab=task');

    AF::assertPage($response, 'Admin/Reports/Index');
    $items = AF::listOf(AF::props($response), 'items');
    expect(array_column($items, 'target_ulid'))->toBe([$older->ulid, $newer->ulid])
        ->and(array_column($items, 'count'))->toBe([1, 2])
        ->and($items[1]['reasons'])->toContain('scam');
});

it('lists user reports on the users tab only', function () {
    $target = T::poster(0);
    R::reportRow(T::poster(0, 2), 'user', $target->id, $target->id);
    R::reportRow(T::poster(0, 2), 'task', T::task($this->poster)->id, $this->poster->id);

    $items = AF::listOf(AF::props(AF::get($this->staff, '/admin/reports?tab=user')), 'items');

    expect(array_column($items, 'target_ulid'))->toBe([$target->ulid]);
});

it('lists held tasks on the held tab', function () {
    $held = T::task($this->poster, ['moderation' => TaskModeration::Held]);
    T::task($this->poster);

    $items = AF::listOf(AF::props(AF::get($this->staff, '/admin/reports?tab=held')), 'items');

    expect(array_column($items, 'target_ulid'))->toBe([$held->ulid]);
});

it('passes report details to the page as the plain string that was stored', function (string $details) {
    $target = T::poster(0);
    $id = R::reportRow(T::poster(0, 2), 'user', $target->id, $target->id);
    DB::table('reports')->where('id', $id)->update(['details' => $details]);

    $response = AF::get($this->staff, "/admin/reports/user/{$target->ulid}");

    AF::assertPage($response, 'Admin/Reports/Show');
    $reports = AF::props($response)['reports'];
    expect($reports)->toHaveCount(1)
        ->and($reports[0]['details'])->toBe($details)
        ->and($reports[0]['reporter_tier'])->toBe(2)
        ->and($reports[0]['reason'])->toBe('scam');
})->with([
    'script tag' => ['<script>alert(1)</script>'],
    'image onerror' => ['<img src=x onerror=alert(1)>'],
]);

it('shows the reported chat message with the messages around it', function () {
    $task = W::assigned($this->poster, $this->worker);
    foreach (range(1, 3) as $i) {
        W::chat($task, $this->poster, "Mensahe bago {$i}");
    }
    $message = W::chat($task, $this->worker, 'Ang reported na mensahe');
    R::reportRow($this->poster, 'chat_message', $message->id, $this->worker->id);

    $json = AF::propsJson(AF::get($this->staff, "/admin/reports/chat_message/{$message->ulid}"));

    expect($json)->toContain('Ang reported na mensahe')->toContain('Mensahe bago 3');
});

it('writes one sensitive_view on the reported message each time the chat context is shown, and none once no report is open', function () {
    $task = W::assigned($this->poster, $this->worker);
    W::chat($task, $this->poster, 'Mensahe bago');
    $message = W::chat($task, $this->worker, 'Ang reported na mensahe');
    $report = R::reportRow($this->poster, 'chat_message', $message->id, $this->worker->id);

    AF::get($this->staff, "/admin/reports/chat_message/{$message->ulid}")->assertOk();
    AF::get($this->staff, "/admin/reports/chat_message/{$message->ulid}")->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['chat_message'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$message->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$this->staff->id]);

    DB::table('reports')->where('id', $report)->update(['status' => 'dismissed']);
    $response = AF::get($this->staff, "/admin/reports/chat_message/{$message->ulid}");

    expect(AF::props($response)['target']['context'])->toBeNull()
        ->and(AF::sensitiveViews())->toBe(2);
});

it('greys out a target that is the staff member\'s own account', function () {
    $staff = AF::staff('moderator', linked: $this->worker);
    R::reportRow($this->poster, 'user', $this->worker->id, $this->worker->id);

    expect(AF::props(AF::get($staff, "/admin/reports/user/{$this->worker->ulid}"))['own_account'])->toBeTrue();
});

it('answers 404 to an unknown report type', function () {
    AF::get($this->staff, "/admin/reports/wallet/{$this->poster->ulid}")->assertNotFound();
});

it('shows staff linked to the reported user the reports without their details', function () {
    $staff = AF::staff('moderator', linked: $this->worker);
    $id = R::reportRow($this->poster, 'user', $this->worker->id, $this->worker->id);
    DB::table('reports')->where('id', $id)->update(['details' => 'Nanghingi ng dagdag na bayad sa labas ng app.']);

    $response = AF::get($staff, "/admin/reports/user/{$this->worker->ulid}");

    AF::assertPage($response, 'Admin/Reports/Show');
    $reports = AF::props($response)['reports'];
    expect($reports)->toHaveCount(1)
        ->and($reports[0]['details'])->toBeNull()
        ->and($reports[0]['reason'])->toBe('scam')
        ->and(AF::propsJson($response))->not->toContain('Nanghingi ng dagdag na bayad');
});

it('shows staff linked to a party of the chat a reported message without the chat around it, and logs no view', function () {
    $task = W::assigned($this->poster, $this->worker);
    W::chat($task, $this->poster, 'Mensahe bago ang reported');
    $message = W::chat($task, $this->worker, 'Ang reported na mensahe');
    W::chat($task, $this->poster, 'Mensahe pagkatapos ng reported');
    R::reportRow(T::poster(0, 2), 'chat_message', $message->id, $this->worker->id);

    $response = AF::get(AF::staff('moderator', linked: $this->poster), "/admin/reports/chat_message/{$message->ulid}");

    AF::assertPage($response, 'Admin/Reports/Show');
    expect(AF::props($response)['own_account'])->toBeTrue()
        ->and(AF::props($response)['target']['context'])->toBeNull()
        ->and(AF::propsJson($response))->not->toContain('Mensahe bago ang reported')->not->toContain('Mensahe pagkatapos ng reported')
        ->and(AF::sensitiveViews())->toBe(0);
});

// --- what the page offers --------------------------------------------------------------

it('tells the report page which actions the staff member may take on a task (:dataset)', function (string $moderation, bool $openReport, array $expected) {
    $task = T::task($this->poster, ['moderation' => TaskModeration::from($moderation)]);
    if ($openReport) {
        R::reportRow(T::poster(0, 2), 'task', $task->id, $this->poster->id);
    }

    expect(AF::props(AF::get($this->staff, "/admin/reports/task/{$task->ulid}"))['can'])->toBe($expected);
})->with([
    'clean with a report' => ['clean', true, ['approve' => false, 'hide' => true, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => true]],
    'held, no report' => ['held', false, ['approve' => true, 'hide' => true, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => false]],
    'hidden with a report' => ['hidden', true, ['approve' => false, 'hide' => false, 'restore' => true, 'warn' => false, 'suspend' => false, 'dismiss' => false]],
]);

it('offers no task action on a deleted task, only the dismissal', function () {
    $task = T::task($this->poster);
    R::reportRow(T::poster(0, 2), 'task', $task->id, $this->poster->id);
    $task->delete();

    expect(AF::props(AF::get($this->staff, "/admin/reports/task/{$task->ulid}"))['can'])
        ->toBe(['approve' => false, 'hide' => false, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => true]);
});

it('offers warn to every role and suspend only to owner and admin on an active reported user (:dataset)', function (string $role, bool $suspend) {
    $target = T::poster(0);
    R::reportRow(T::poster(0, 2), 'user', $target->id, $target->id);

    expect(AF::props(AF::get(AF::staff($role), "/admin/reports/user/{$target->ulid}"))['can'])
        ->toBe(['approve' => false, 'hide' => false, 'restore' => false, 'warn' => true, 'suspend' => $suspend, 'dismiss' => true]);
})->with([['owner', true], ['admin', true], ['moderator', false]]);

it('offers no warn or suspend on a suspended or closed user (:dataset)', function (string $status, bool $warn) {
    $target = T::poster(0);
    $target->forceFill(['status' => $status])->save();
    R::reportRow(T::poster(0, 2), 'user', $target->id, $target->id);

    $can = AF::props(AF::get(AF::staff('admin'), "/admin/reports/user/{$target->ulid}"))['can'];

    expect($can['warn'])->toBe($warn)
        ->and($can['suspend'])->toBeFalse();
})->with([['suspended', true], ['closed', false]]);

it('offers nothing on the staff member\'s own account', function () {
    R::reportRow($this->poster, 'user', $this->worker->id, $this->worker->id);

    expect(AF::props(AF::get(AF::staff('admin', linked: $this->worker), "/admin/reports/user/{$this->worker->ulid}"))['can'])
        ->toBe(['approve' => false, 'hide' => false, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => false]);
});

// --- fix round 2: reporter and thread worker count as the staff member's own (owner decision O2)

it('greys the page for staff whose linked account filed an open report on the target, without details, and offers nothing', function () {
    $target = T::poster(0);
    $id = R::reportRow($this->worker, 'user', $target->id, $target->id);
    DB::table('reports')->where('id', $id)->update(['details' => 'Sinabihan ako ng masama sa chat.']);

    $response = AF::get(AF::staff('admin', linked: $this->worker), "/admin/reports/user/{$target->ulid}");

    AF::assertPage($response, 'Admin/Reports/Show');
    expect(AF::props($response)['own_account'])->toBeTrue()
        ->and(AF::props($response)['reports'][0]['details'])->toBeNull()
        ->and(AF::props($response)['can'])->toBe(['approve' => false, 'hide' => false, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => false])
        ->and(AF::propsJson($response))->not->toContain('Sinabihan ako ng masama');
});

it('greys a reported chat message for staff who filed the report, with no chat around it and no view logged', function () {
    $task = W::assigned($this->poster, $this->worker);
    W::chat($task, $this->worker, 'Mensahe bago ang reported');
    $message = W::chat($task, $this->worker, 'Ang reported na mensahe');
    $reporter = T::poster(0, 2);
    R::reportRow($reporter, 'chat_message', $message->id, $this->worker->id);

    $response = AF::get(AF::staff('moderator', linked: $reporter), "/admin/reports/chat_message/{$message->ulid}");

    expect(AF::props($response)['own_account'])->toBeTrue()
        ->and(AF::props($response)['target']['context'])->toBeNull()
        ->and(AF::propsJson($response))->not->toContain('Mensahe bago ang reported')
        ->and(AF::sensitiveViews())->toBe(0);
});

it('greys a reported chat message for staff linked to the worker of its thread who is not the task\'s worker, with no chat around it and no view logged', function () {
    $task = T::task($this->poster);
    $applicant = A::worker();
    W::chat($task, $applicant, 'Pwede po ba bukas?', ['worker_id' => $applicant->id]);
    $message = W::chat($task, $this->poster, 'Ang reported na mensahe', ['worker_id' => $applicant->id]);
    R::reportRow($applicant, 'chat_message', $message->id, $this->poster->id, 'dismissed');
    R::reportRow(T::poster(0, 2), 'chat_message', $message->id, $this->poster->id);

    $response = AF::get(AF::staff('owner', linked: $applicant), "/admin/reports/chat_message/{$message->ulid}");

    expect(AF::props($response)['own_account'])->toBeTrue()
        ->and(AF::props($response)['target']['context'])->toBeNull()
        ->and(AF::props($response)['can'])->toBe(['approve' => false, 'hide' => false, 'restore' => false, 'warn' => false, 'suspend' => false, 'dismiss' => false])
        ->and(AF::propsJson($response))->not->toContain('Pwede po ba bukas?')
        ->and(AF::sensitiveViews())->toBe(0);
});

it('offers no dismissal when the staff member\'s linked account filed one of the target\'s open reports, as the dismissal would refuse it', function () {
    $task = T::task($this->poster);
    $own = T::poster(0, 2);
    R::reportRow($own, 'task', $task->id, $this->poster->id);
    R::reportRow(T::poster(0, 2), 'task', $task->id, $this->poster->id);
    $staff = AF::staff('admin', linked: $own);

    expect(AF::props(AF::get($staff, "/admin/reports/task/{$task->ulid}"))['can']['dismiss'])->toBeFalse();
    AF::assertSelfRefused(AF::post($staff, "/admin/reports/task/{$task->ulid}/dismiss", ['reason' => 'Checked the photos and the description.']));
});

it('still offers the dismissal when the staff member\'s linked account filed only a closed report on the target', function () {
    $task = T::task($this->poster);
    $own = T::poster(0, 2);
    R::reportRow($own, 'task', $task->id, $this->poster->id, 'dismissed');
    R::reportRow(T::poster(0, 2), 'task', $task->id, $this->poster->id);

    expect(AF::props(AF::get(AF::staff('admin', linked: $own), "/admin/reports/task/{$task->ulid}"))['can']['dismiss'])->toBeTrue();
});
