<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * A funded task assigned to a worker, with $notSelected other applicants who were not picked.
 *
 * @return array{task: Task, worker: User, application: Application, poster: User}
 */
function dropWorld(int $reopenCount = 0, int $notSelected = 2): array
{
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task, $application] = A::assigned($poster, $worker, ['reopen_count' => $reopenCount], $notSelected);

    return ['task' => $task, 'worker' => $worker, 'application' => $application, 'poster' => $poster];
}

// --- the reopen -------------------------------------------------------------------------

it('releases the application and returns it in the MyApplication shape with status released', function () {
    $w = dropWorld();

    $response = A::dropout($w['worker'], $w['task'], 'Nagkasakit po ako, pasensya na.')->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(A::MY_APPLICATION_KEYS)
        ->and($data['ulid'])->toBe($w['application']->ulid)
        ->and($data['status'])->toBe('released')
        ->and($data['decided_at'])->toMatch(AuthFixtures::ISO_Z);
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
    $fresh = $w['application']->fresh();
    expect($fresh->status)->toBe(ApplicationStatus::Released)
        ->and($fresh->shortlisted)->toBeFalse();
});

it('records who dropped out, why and when, and counts the dropout', function () {
    $w = dropWorld();

    A::dropout($w['worker'], $w['task'], 'Nagkasakit po ako, pasensya na.')->assertOk();

    $row = DB::table('task_released_workers')->where('task_id', $w['task']->id)->sole();
    expect((int) $row->worker_id)->toBe($w['worker']->id)
        ->and($row->reason)->toBe('Nagkasakit po ako, pasensya na.')
        ->and($row->released_at)->not->toBeNull()
        ->and(A::dropouts($w['worker']))->toBe(1);
});

it('stores no reason when none is sent', function () {
    $w = dropWorld();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(DB::table('task_released_workers')->where('task_id', $w['task']->id)->value('reason'))->toBeNull();
});

it('reopens the task: open, no worker, no accepted_at, reopen_count + 1, version + 1, applications open again', function () {
    $w = dropWorld();

    A::dropout($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Open)
        ->and($fresh->worker_id)->toBeNull()
        ->and($fresh->accepted_at)->toBeNull()
        ->and($fresh->reopen_count)->toBe(1)
        ->and($fresh->version)->toBe($w['task']->version + 1)
        ->and($fresh->applications_open)->toBeTrue()
        ->and($fresh->applications_closed_reason)->toBeNull();
    A::assertInvariants($w['task']);
});

it('brings every not_selected applicant back to pending and recounts', function () {
    $w = dropWorld(notSelected: 3);

    A::dropout($w['worker'], $w['task'])->assertOk();

    $pending = Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::Pending)->get();
    expect($pending)->toHaveCount(3)
        ->and($pending->every(fn (Application $a) => $a->decided_at === null))->toBeTrue()
        ->and($w['task']->fresh()->applicant_count)->toBe(3)
        ->and($w['task']->fresh()->shortlist_count)->toBe(0)
        ->and(Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::Released)->count())->toBe(1);
    A::assertInvariants($w['task']);
});

it('does not bring back a withdrawn or expired application', function () {
    $w = dropWorld(notSelected: 1);
    $withdrawn = A::application($w['task'], A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($withdrawn->fresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($w['task']->fresh()->applicant_count)->toBe(1);
});

it('leaves a suspended or closed not_selected applicant not_selected on a reopen, and tells them nothing (:dataset)', function (UserStatus $status) {
    $w = dropWorld(notSelected: 2);
    [$kept, $restored] = Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::NotSelected)->orderBy('id')->get()->all();
    User::query()->whereKey($kept->worker_id)->update(['status' => $status]);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($kept->fresh()->status)->toBe(ApplicationStatus::NotSelected)
        ->and($restored->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($w['task']->fresh()->applicant_count)->toBe(1)
        ->and(A::noticeCount($kept->worker_id, 'task_reopened'))->toBe(0)
        ->and(A::noticeCount($restored->worker_id, 'task_reopened'))->toBe(1);
    A::assertInvariants($w['task']);
})->with([UserStatus::Suspended, UserStatus::Closed]);

it('tells the poster and each restored applicant task_reopened after commit', function () {
    $w = dropWorld(notSelected: 2);
    $restored = Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::NotSelected)->pluck('worker_id')->all();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(A::noticeCount($w['poster'], 'task_reopened'))->toBe(1)
        ->and(A::notices($w['poster'], 'task_reopened')->sole()['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(A::noticeCount(null, 'task_reopened'))->toBe(3)
        ->and(A::noticeCount($w['worker'], 'task_reopened'))->toBe(0);

    foreach ($restored as $id) {
        expect(A::noticeCount($id, 'task_reopened'))->toBe(1);
    }
});

it('moves no points on a normal reopen: the escrow stays locked for the next pick', function () {
    $w = dropWorld();
    $before = W::state();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(W::state())->toBe($before)
        ->and(W::wallet($w['poster'])->locked)->toBe(300);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('takes the exact pin away from the released worker at once', function () {
    $w = dropWorld();
    expect(T::get($w['worker'], "/api/v1/tasks/{$w['task']->ulid}")->json('data.location.landmark'))->toBe(T::LANDMARK);

    A::dropout($w['worker'], $w['task'])->assertOk();

    $after = T::get($w['worker'], "/api/v1/tasks/{$w['task']->ulid}")->assertOk();
    expect($after->json('data'))->not->toHaveKey('location')
        ->and($after->json('data.my_role'))->toBeNull()
        ->and($after->json('data.my_application.status'))->toBe('released');
    T::assertNoExactPin($after);
});

it('never lets the released worker apply to the task again', function () {
    $w = dropWorld();
    A::dropout($w['worker'], $w['task'])->assertOk();

    assertErrorShape(A::apply($w['worker'], $w['task']), 403, 'RELEASED_FROM_TASK');
    expect(Application::query()->where('task_id', $w['task']->id)->where('worker_id', $w['worker']->id)->count())->toBe(1);
});

it('reopens at the cap of 15 pending as full, and below it as open', function (int $restored, bool $open) {
    $poster = T::poster(1000);
    $worker = A::worker();
    [$task] = A::assigned($poster, $worker, [], $restored);

    A::dropout($worker, $task)->assertOk();

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Open)
        ->and($fresh->applicant_count)->toBe($restored)
        ->and($fresh->applications_open)->toBe($open)
        ->and($fresh->applications_closed_reason)->toBe($open ? null : ApplicationsClosedReason::Full);
    A::assertInvariants($task);
})->with([
    '14 restored stay open' => [14, true],
    '15 restored are full' => [15, false],
]);

it('puts the band of the poster current standing on the reopened task', function () {
    $w = dropWorld();
    DB::table('user_stats')->where('user_id', $w['poster']->id)->update(['standing' => 70]);
    expect($w['task']->fresh()->standing_band)->toBe(2);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->standing_band)->toBe(1);
});

it('reopens even when the deadline has already passed', function () {
    $w = dropWorld();
    $w['task']->forceFill(['deadline_at' => now()->subHour()])->save();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Open);
});

it('lets the poster pick again after a reopen, end to end', function () {
    $w = dropWorld(notSelected: 2);
    $restored = Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::NotSelected)->orderBy('id')->get();
    A::dropout($w['worker'], $w['task'])->assertOk();

    $listed = A::ulids(A::applicants($w['poster'], $w['task']));
    expect($listed)->toEqualCanonicalizing($restored->pluck('ulid')->all());

    A::accept($w['poster'], $restored[0])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Assigned)
        ->and($fresh->worker_id)->toBe($restored[0]->worker_id)
        ->and($fresh->reopen_count)->toBe(1)
        ->and($fresh->version)->toBe($w['task']->version + 2)
        ->and($restored[1]->fresh()->status)->toBe(ApplicationStatus::NotSelected)
        ->and($w['application']->fresh()->status)->toBe(ApplicationStatus::Released);
    A::assertInvariants($w['task']);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('reopens on the first and second dropout and cancels on the third (:dataset)', function (int $reopenCount, bool $reopens) {
    $w = dropWorld($reopenCount);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe($reopens ? TaskStatus::Open : TaskStatus::Cancelled);
})->with([
    'first dropout' => [0, true],
    'second dropout' => [1, true],
    'third dropout' => [2, false],
]);

it('follows the max_reopens setting', function () {
    A::setLimit('max_reopens', 1);
    $w = dropWorld(reopenCount: 1);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Cancelled);
});

// --- the third dropout ------------------------------------------------------------------

it('cancels the task on the third dropout with reason worker_dropout and a full refund in one balanced group', function () {
    $w = dropWorld(reopenCount: 2);

    $response = A::dropout($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($response->json('data.status'))->toBe('released')
        ->and($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBe(TaskCancelReason::WorkerDropout)
        ->and($fresh->cancelled_at)->not->toBeNull()
        ->and($fresh->worker_id)->toBeNull()
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->version)->toBe($w['task']->version + 1)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(T::ledgerLegs($w['task'], 'refund'))->toBe([[$w['poster']->id, 'locked', -300], [$w['poster']->id, 'available', 300]])
        ->and(W::wallet($w['poster'])->available)->toBe(1000)
        ->and(W::wallet($w['poster'])->locked)->toBe(0)
        ->and(DB::table('ledger_entries')->where('task_id', $w['task']->id)->where('type', 'refund')->pluck('idempotency_key')->all())->toBe(["settle:task:{$w['task']->id}:1", "settle:task:{$w['task']->id}:2"]);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('expires the pending and not_selected applications of the cancelled task and keeps the released one', function () {
    $w = dropWorld(reopenCount: 2, notSelected: 2);
    $pending = A::application($w['task'], A::worker());

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($pending->fresh()->status)->toBe(ApplicationStatus::Expired)
        ->and(Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::Expired)->count())->toBe(3)
        ->and($w['application']->fresh()->status)->toBe(ApplicationStatus::Released)
        ->and($w['task']->fresh()->applicant_count)->toBe(0);
    A::assertInvariants($w['task']);
});

it('tells the poster and the applicants cancelled and nobody task_reopened on the third dropout', function () {
    $w = dropWorld(reopenCount: 2, notSelected: 2);

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(A::noticeCount($w['poster'], 'cancelled'))->toBe(1)
        ->and(A::noticeCount(null, 'cancelled'))->toBe(3)
        ->and(A::noticeCount(null, 'task_reopened'))->toBe(0)
        ->and(A::noticeCount($w['worker'], 'cancelled'))->toBe(0);
});

it('answers a retry of the third dropout with 200, one refund and no new notices', function () {
    $w = dropWorld(reopenCount: 2);
    A::dropout($w['worker'], $w['task'])->assertOk();
    $state = W::state();
    $notices = A::noticeCount();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect(W::state())->toBe($state)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(A::noticeCount())->toBe($notices)
        ->and(A::dropouts($w['worker']))->toBe(1);
});

it('lets the poster see the cancelled task with the dropout reason', function () {
    $w = dropWorld(reopenCount: 2);
    A::dropout($w['worker'], $w['task'])->assertOk();

    $data = T::get($w['poster'], "/api/v1/tasks/{$w['task']->ulid}")->assertOk()->json('data');

    expect($data['status'])->toBe('cancelled')
        ->and($data['cancel_reason'])->toBe('worker_dropout');
});

// --- retries, states and permissions ----------------------------------------------------

it('answers a retry with 200 and writes nothing: no second dropout, no second notice, no version bump', function () {
    $w = dropWorld();
    A::dropout($w['worker'], $w['task'])->assertOk();
    $after = $w['task']->fresh();
    $notices = A::noticeCount();
    $this->travel(5)->minutes();

    $retry = A::dropout($w['worker'], $w['task'])->assertOk();

    expect($retry->json('data.status'))->toBe('released')
        ->and(A::dropouts($w['worker']))->toBe(1)
        ->and($w['task']->fresh()->version)->toBe($after->version)
        ->and($w['task']->fresh()->reopen_count)->toBe(1)
        ->and(A::noticeCount())->toBe($notices)
        ->and(DB::table('task_released_workers')->where('task_id', $w['task']->id)->count())->toBe(1);
});

it('answers the retry of a released worker with 200 even after the task was assigned to someone else', function () {
    $w = dropWorld(notSelected: 1);
    A::dropout($w['worker'], $w['task'])->assertOk();
    $next = Application::query()->where('task_id', $w['task']->id)->where('status', ApplicationStatus::Pending)->sole();
    A::accept($w['poster'], $next)->assertOk();
    $task = $w['task']->fresh();

    A::dropout($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->version)->toBe($task->version)
        ->and($w['task']->fresh()->worker_id)->toBe($next->worker_id)
        ->and(A::dropouts($w['worker']))->toBe(1);
});

it('refuses a dropout after the task started with 409 INVALID_TRANSITION (:dataset)', function (TaskStatus $status) {
    $w = dropWorld();
    $w['task']->forceFill(['status' => $status])->save();

    $response = A::dropout($w['worker'], $w['task']);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and(A::dropouts($w['worker']))->toBe(0)
        ->and($w['application']->fresh()->status)->toBe(ApplicationStatus::Accepted)
        ->and(DB::table('task_released_workers')->count())->toBe(0);
})->with([TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Disputed, TaskStatus::Completed]);

it('refuses everyone who is not the accepted worker: 403 for the poster and an open-task bystander, 404 where the task is hidden', function () {
    $w = dropWorld();
    $open = A::task(T::poster(0));
    [[$applicant]] = A::pendingApplicants($open, 1);
    $held = A::task(T::poster(0), ['moderation' => TaskModeration::Held]);

    A::dropout($w['poster'], $w['task'])->assertForbidden();
    assertErrorShape(A::dropout(A::worker(), $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(A::dropout($applicant, $open), 403, 'FORBIDDEN');
    assertErrorShape(A::dropout(A::worker(), $open), 403, 'FORBIDDEN');
    assertErrorShape(A::dropout(A::worker(), $held), 404, 'NOT_FOUND');
    A::dropout($w['worker'], '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('refuses a suspended worker with 403 ACCOUNT_SUSPENDED and requires authentication', function () {
    $w = dropWorld();
    $w['worker']->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(A::dropout($w['worker'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    A::guest()->postJson("/api/v1/tasks/{$w['task']->ulid}/withdraw")->assertUnauthorized();
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('refuses a reason over 255 characters or that is not text with 422 and accepts 255', function () {
    $w = dropWorld();

    AuthFixtures::assertValidationError(A::dropout($w['worker'], $w['task'], str_repeat('a', 256)), 'reason');
    AuthFixtures::assertValidationError(A::call($w['worker'], 'POST', "/api/v1/tasks/{$w['task']->ulid}/withdraw", ['reason' => ['a']]), 'reason');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
    A::dropout($w['worker'], $w['task'], str_repeat('a', 255))->assertOk();
});

it('shows the dropout reason in no response to the poster', function () {
    $w = dropWorld(notSelected: 1);
    A::dropout($w['worker'], $w['task'], 'Nagkasakit po ako, sikreto.')->assertOk();

    foreach ([T::get($w['poster'], "/api/v1/tasks/{$w['task']->ulid}"), A::applicants($w['poster'], $w['task'], ['status' => 'all']), A::show($w['poster'], $w['application'])] as $response) {
        expect((string) $response->getContent())->not->toContain('sikreto');
    }
});
