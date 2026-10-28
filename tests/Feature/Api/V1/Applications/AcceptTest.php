<?php

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * A funded task with a chosen applicant, two other pending ones, one withdrawn and one expired.
 *
 * @return array{task: Task, worker: User, application: Application, others: list<array{0: User, 1: Application}>, withdrawn: Application, expired: Application}
 */
function acceptWorld(): array
{
    $task = A::lockedTask();
    $worker = A::worker(2, stats: ['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58]);
    $application = A::application($task, $worker, ['shortlisted' => true]);
    $others = A::pendingApplicants($task, 2);
    $withdrawn = A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);
    $expired = A::application($task, A::worker(), ['status' => ApplicationStatus::Expired, 'decided_at' => now()]);

    return compact('task', 'worker', 'application', 'others', 'withdrawn', 'expired');
}

it('assigns the task to the chosen worker and returns the task for the poster with the worker and the exact pin', function () {
    $w = acceptWorld();

    $response = A::accept($w['task']->poster, $w['application'])->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['ulid'])->toBe($w['task']->ulid)
        ->and($data['status'])->toBe('assigned')
        ->and($data['applicant_count'])->toBe(0)
        ->and($data['applications_open'])->toBeFalse()
        ->and($data['applications_closed_reason'])->toBe('accepted')
        ->and($data['reopen_count'])->toBe(0)
        ->and($data['my_role'])->toBe('poster')
        ->and(array_keys($data['worker']))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and($data['worker']['ulid'])->toBe($w['worker']->ulid)
        ->and($data['worker']['verified'])->toBeTrue()
        ->and($data['location']['landmark'])->toBe(T::LANDMARK);
});

it('writes the assignment: status, worker, accepted_at, closed reason and version + 1', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Assigned)
        ->and($fresh->worker_id)->toBe($w['worker']->id)
        ->and($fresh->accepted_at)->not->toBeNull()
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBe(ApplicationsClosedReason::Accepted)
        ->and($fresh->applicant_count)->toBe(0)
        ->and($fresh->shortlist_count)->toBe(0)
        ->and($fresh->reopen_count)->toBe(0)
        ->and($fresh->version)->toBe($w['task']->version + 1);
    A::assertInvariants($w['task']);
});

it('marks the chosen application accepted and every other pending one not_selected, leaving the rest alone', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    $accepted = $w['application']->fresh();
    expect($accepted->status)->toBe(ApplicationStatus::Accepted)
        ->and($accepted->decided_at)->not->toBeNull();

    foreach ($w['others'] as [, $other]) {
        $fresh = $other->fresh();
        expect($fresh->status)->toBe(ApplicationStatus::NotSelected)
            ->and($fresh->decided_at)->not->toBeNull();
    }

    expect($w['withdrawn']->fresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($w['expired']->fresh()->status)->toBe(ApplicationStatus::Expired);
});

it('moves no points: no ledger row, no wallet change, ledger:check clean', function () {
    $w = acceptWorld();
    $before = W::state();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    expect(W::state())->toBe($before);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('tells the chosen worker accepted and every other pending applicant not_selected, once, after commit', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    $accepted = A::notices($w['worker'], 'accepted');
    expect($accepted)->toHaveCount(1)
        ->and($accepted->sole()['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(array_keys($accepted->sole()['data']))->toEqualCanonicalizing(A::TASK_NOTICE_KEYS)
        ->and(A::noticeCount(null, 'not_selected'))->toBe(2)
        ->and(A::noticeCount($w['worker'], 'not_selected'))->toBe(0);

    foreach ($w['others'] as [$other]) {
        expect(A::noticeCount($other, 'not_selected'))->toBe(1);
    }

    expect(A::noticeCount($w['withdrawn']->worker_id))->toBe(0)
        ->and(A::noticeCount($w['expired']->worker_id))->toBe(0)
        ->and(A::noticeCount($w['task']->poster_id))->toBe(0);
});

it('puts no phone, pin, landmark, note or message text in the accept notices', function () {
    $w = acceptWorld();
    $w['application']->forceFill(['note' => 'Tawag [number hidden] po'])->save();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    $all = json_encode(A::notices()->all());
    expect($all)->not->toContain(T::LANDMARK)->not->toContain('9.30712')->not->toContain('Tawag')->not->toContain($w['worker']->phone);
});

it('gives the picked worker the exact pin, and nobody else', function () {
    $w = acceptWorld();
    A::accept($w['task']->poster, $w['application'])->assertOk();

    $asWorker = T::get($w['worker'], "/api/v1/tasks/{$w['task']->ulid}")->assertOk();
    $loser = T::get($w['others'][0][0], "/api/v1/tasks/{$w['task']->ulid}");
    $stranger = T::get(A::worker(), "/api/v1/tasks/{$w['task']->ulid}");

    expect($asWorker->json('data.my_role'))->toBe('worker')
        ->and($asWorker->json('data.location.landmark'))->toBe(T::LANDMARK)
        ->and($asWorker->json('data.location.lat'))->toEqualWithDelta(T::PIN_LAT, 0.000001);
    $loser->assertNotFound();
    $stranger->assertNotFound();
    T::assertNoExactPin($loser);
});

it('answers a replay of the same accept with 200 and writes nothing more', function () {
    $w = acceptWorld();
    $first = A::accept($w['task']->poster, $w['application'])->assertOk();
    $after = $w['task']->fresh();
    $this->travel(5)->minutes();

    $second = A::accept($w['task']->poster, $w['application'])->assertOk();

    expect($second->json('data.status'))->toBe('assigned')
        ->and($second->json('data.worker.ulid'))->toBe($first->json('data.worker.ulid'))
        ->and($w['task']->fresh()->version)->toBe($after->version)
        ->and($w['task']->fresh()->accepted_at->equalTo($after->accepted_at))->toBeTrue()
        ->and(A::noticeCount($w['worker'], 'accepted'))->toBe(1)
        ->and(A::noticeCount(null, 'not_selected'))->toBe(2);
});

it('refuses another application on an assigned task with 409 INVALID_TRANSITION assigned', function () {
    $w = acceptWorld();
    A::accept($w['task']->poster, $w['application'])->assertOk();
    $version = $w['task']->fresh()->version;

    $response = A::accept($w['task']->poster, $w['others'][0][1]);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => 'assigned'])
        ->and($w['task']->fresh()->version)->toBe($version)
        ->and($w['task']->fresh()->worker_id)->toBe($w['worker']->id);
});

it('refuses an application that is not pending with 409 APPLICATION_NOT_PENDING (:dataset)', function (string $which, string $status) {
    $w = acceptWorld();

    $response = A::accept($w['task']->poster, $w[$which]);

    assertErrorShape($response, 409, 'APPLICATION_NOT_PENDING');
    expect($response->json('errors'))->toBe(['status' => $status])
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::Open);
})->with([
    'withdrawn' => ['withdrawn', 'withdrawn'],
    'expired' => ['expired', 'expired'],
]);

it('refuses a held task with 409 TASK_UNDER_REVIEW', function () {
    $w = acceptWorld();
    $w['task']->forceFill(['moderation' => TaskModeration::Held])->save();

    assertErrorShape(A::accept($w['task']->poster, $w['application']), 409, 'TASK_UNDER_REVIEW');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Open);
});

it('refuses a task past its deadline with 409 DEADLINE_PASSED', function () {
    $w = acceptWorld();
    $w['task']->forceFill(['deadline_at' => now()->subMinute()])->save();

    assertErrorShape(A::accept($w['task']->poster, $w['application']), 409, 'DEADLINE_PASSED');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Open);
});

it('refuses a cancelled task with 409 INVALID_TRANSITION cancelled', function () {
    $w = acceptWorld();
    $w['task']->forceFill(['status' => TaskStatus::Cancelled])->save();

    $response = A::accept($w['task']->poster, $w['application']);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => 'cancelled']);
});

it('refuses a worker who cannot take tasks with 409 WORKER_UNAVAILABLE (:dataset)', function (Closure $break) {
    $w = acceptWorld();
    $break($w['worker']);

    assertErrorShape(A::accept($w['task']->poster, $w['application']), 409, 'WORKER_UNAVAILABLE');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Open)
        ->and($w['application']->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and(A::noticeCount())->toBe(0);
})->with([
    'suspended' => [fn (User $worker) => $worker->forceFill(['status' => UserStatus::Suspended])->save()],
    'closed' => [fn (User $worker) => $worker->forceFill(['status' => UserStatus::Closed])->save()],
    'deleted' => [fn (User $worker) => $worker->delete()],
]);

it('sends nothing and keeps every application pending when the accept is refused', function () {
    $w = acceptWorld();
    $w['task']->forceFill(['deadline_at' => now()->subMinute()])->save();

    A::accept($w['task']->poster, $w['application']);

    expect(A::noticeCount())->toBe(0)
        ->and(Application::query()->where('status', ApplicationStatus::Pending)->count())->toBe(3);
});

it('accepts a band 0 worker and changes no standing for either side', function () {
    $w = acceptWorld();
    A::setStanding($w['worker'], 20);

    A::accept($w['task']->poster, $w['application'])->assertOk();

    expect(A::standing($w['worker']))->toBe(20)
        ->and(A::standing($w['task']->poster))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0)
        ->and($w['task']->fresh()->worker_id)->toBe($w['worker']->id);
});

it('leaves the standing of the applicants who were not picked alone', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    foreach ($w['others'] as [$other]) {
        expect(A::standing($other))->toBe(100);
    }

    expect(A::standing($w['worker']))->toBe(100);
});

it('still accepts after the poster closed applications and when the task was closed as full', function (ApplicationsClosedReason $reason) {
    $w = acceptWorld();
    $w['task']->forceFill(['applications_open' => false, 'applications_closed_reason' => $reason])->save();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    expect($w['task']->fresh()->applications_closed_reason)->toBe(ApplicationsClosedReason::Accepted);
})->with([ApplicationsClosedReason::PosterClosed, ApplicationsClosedReason::Full]);

it('refuses the applicant with 403, a stranger with 404 and a suspended poster with 403 ACCOUNT_SUSPENDED', function () {
    $w = acceptWorld();

    A::accept($w['worker'], $w['application'])->assertForbidden();
    assertErrorShape(A::accept(A::worker(), $w['application']), 404, 'NOT_FOUND');
    assertErrorShape(A::accept(T::poster(0), $w['application']), 404, 'NOT_FOUND');
    $w['task']->poster->forceFill(['status' => UserStatus::Suspended])->save();
    assertErrorShape(A::accept($w['task']->poster, $w['application']), 403, 'ACCOUNT_SUSPENDED');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Open);
});

it('answers 404 for an unknown application and 401 without a token', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    A::guest()->postJson("/api/v1/applications/{$w['application']->ulid}/accept")->assertUnauthorized();
});

it('leaves exactly one accepted application, belonging to the worker of the task', function () {
    $w = acceptWorld();

    A::accept($w['task']->poster, $w['application'])->assertOk();

    expect(DB::table('applications')->where('task_id', $w['task']->id)->where('status', 'accepted')->count())->toBe(1);
    A::assertInvariants($w['task']);
});

it('lets both sides keep reading the messages after the pick', function () {
    $w = acceptWorld();
    DB::table('application_messages')->insert(['application_id' => $w['application']->id, 'sender_id' => $w['worker']->id, 'body' => 'Tanong', 'created_at' => now()]);

    A::accept($w['task']->poster, $w['application'])->assertOk();

    expect(A::messages($w['task']->poster, $w['application'])->assertOk()->json('data'))->toHaveCount(1)
        ->and(A::messages($w['worker'], $w['application'])->assertOk()->json('data'))->toHaveCount(1);
});
