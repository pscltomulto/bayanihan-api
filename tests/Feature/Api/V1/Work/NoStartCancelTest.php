<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskCancelReason;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10 (0005 S2, Q2, Q3): the poster cancels an assigned task alone
| once min(deadline, accepted_at + timers.no_start_hours (48)) has passed, but
| never before accepted_at + timers.no_start_min_hours (2; owner rule of fix
| round 1), and the worker has not started. Full refund, no standing change to either side,
| the worker loses the pin at once and is told. Before that time the cancel
| answers 409 CANCEL_NEEDS_AGREEMENT; in_progress problems go to a dispute.
*/

beforeEach(fn () => R::boot('tasks.cancel', 'tasks.start'));

/**
 * Ana's 300-point task Ben accepted $hours ago (deadline in 5 days unless given).
 *
 * @return array{poster: User, worker: User, task: Task}
 */
function noStartWorld(float $hours = 48 + 1 / 60, ?Carbon $deadline = null): array
{
    [$poster, $worker] = R::pair();

    return ['poster' => $poster, 'worker' => $worker, 'task' => R::acceptedAgo($poster, $worker, $hours, $deadline)];
}

it('cancels an assigned task 48 hours 1 minute after the pick: 200 cancelled with no_start and version + 1', function () {
    $w = noStartWorld();
    $this->freezeSecond();

    $response = T::cancel($w['poster'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($response->json('data.status'))->toBe('cancelled')
        ->and($response->json('data.cancel_reason'))->toBe('no_start')
        ->and($response->json('data.cancelled_at'))->toBe(now()->utc()->toIso8601ZuluString())
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBe(TaskCancelReason::NoStart)
        ->and($fresh->version)->toBe($w['task']->version + 1);
    R::assertTaskTrustInvariants($fresh);
});

it('refunds the poster in full with one refund group that sums to zero', function () {
    $w = noStartWorld();

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(WF::wallet($w['poster'])->available)->toBe(1000)
        ->and(WF::wallet($w['poster'])->locked)->toBe(0)
        ->and(WF::wallet($w['worker'])->available)->toBe(0)
        ->and(T::ledgerGroups($w['task'], 'task_payout'))->toBe(0)
        ->and(W::settleGroups($w['task']))->toBe(1);
    W::assertGroupsBalanced($w['task']);
    W::assertLedgerClean();
});

it('changes neither side\'s standing (Q2)', function () {
    $w = noStartWorld();

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect(A::standing($w['poster']))->toBe(100)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and(A::noticeCount(null, 'standing_lowered'))->toBe(0)
        ->and(A::dropouts($w['worker']))->toBe(0);
});

it('tells the worker with cancelled, as a row and a push, and writes a system message', function () {
    $w = noStartWorld();
    W::devices($w['worker'], 1);

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect(A::notices($w['worker'], 'cancelled'))->toHaveCount(1)
        ->and(A::notices($w['worker'], 'cancelled')[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(W::pushKinds($w['worker']))->toBe(['cancelled'])
        ->and(A::noticeCount($w['poster'], 'cancelled'))->toBe(0)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->count())->toBe(1);
    expect(R::noticeText($w['worker']))->not->toContain(T::LANDMARK)->not->toContain(T::ADDRESS);
});

it('takes the pin from the worker at once and locks the chat 7 days later', function () {
    $w = noStartWorld();
    $this->freezeSecond();

    T::cancel($w['poster'], $w['task'])->assertOk();

    $hiddenAt = DB::table('task_locations')->where('task_id', $w['task']->id)->value('hidden_at');
    $asWorker = W::show($w['worker'], $w['task'])->assertOk();
    expect(Carbon::parse($hiddenAt)->equalTo(now()))->toBeTrue()
        ->and($asWorker->json('data'))->not->toHaveKey('location')
        ->and(app(ChatService::class)->lockedAt($w['task']->fresh())?->equalTo(now()->addDays(7)))->toBeTrue();
    T::assertNoExactPin($asWorker);
});

it('keeps the worker\'s application accepted', function () {
    $w = noStartWorld();

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect(Application::query()->where('task_id', $w['task']->id)->where('worker_id', $w['worker']->id)->value('status'))->toBe(ApplicationStatus::Accepted);
});

it('is due at the deadline when the deadline comes before 48 hours', function () {
    $w = noStartWorld(10 + 1 / 60, now()->subMinute());

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect($w['task']->fresh()->cancel_reason)->toBe(TaskCancelReason::NoStart);
});

it('refuses before the deadline when the deadline comes before 48 hours, with no_start_at the deadline', function () {
    $deadline = now()->addHour()->startOfSecond();
    $w = noStartWorld(9, $deadline);

    $response = T::cancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_NEEDS_AGREEMENT');
    expect($response->json('errors'))->toBe(['no_start_at' => $deadline->copy()->utc()->toIso8601ZuluString()]);
});

it('refuses at 47 hours 59 minutes with 409 CANCEL_NEEDS_AGREEMENT and no_start_at, writing nothing', function () {
    $w = noStartWorld(47 + 59 / 60);
    $before = WF::state();
    $noStartAt = $w['task']->accepted_at->copy()->addHours(48)->utc()->toIso8601ZuluString();

    $response = T::cancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_NEEDS_AGREEMENT');
    expect($response->json('errors'))->toBe(['no_start_at' => $noStartAt])
        ->and(WF::state())->toBe($before)
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::Assigned)
        ->and($w['task']->fresh()->version)->toBe($w['task']->version)
        ->and(A::standing($w['poster']))->toBe(100)
        ->and(A::noticeCount(null))->toBe(0);
});

it('follows timers.no_start_hours', function () {
    W::setSetting('timers', 'no_start_hours', 12);
    $w = noStartWorld(12 + 1 / 60);

    T::cancel($w['poster'], $w['task'])->assertOk();
});

it('refuses a pick made 30 minutes before the deadline until 2 hours after the pick, then cancels', function () {
    $this->freezeSecond();
    $w = noStartWorld(1, now()->subMinutes(30));
    $floor = $w['task']->accepted_at->copy()->addHours(2);
    $before = WF::state();

    $response = T::cancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_NEEDS_AGREEMENT');
    expect($response->json('errors'))->toBe(['no_start_at' => $floor->copy()->utc()->toIso8601ZuluString()])
        ->and(W::show($w['poster'], $w['task'])->json('data.no_start_cancel_at'))->toBe($floor->copy()->utc()->toIso8601ZuluString())
        ->and(WF::state())->toBe($before)
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);

    $this->travelTo($floor->copy()->subSecond());
    assertErrorShape(T::cancel($w['poster'], $w['task']), 409, 'CANCEL_NEEDS_AGREEMENT');

    $this->travelTo($floor);
    T::cancel($w['poster'], $w['task'])->assertOk();

    expect($w['task']->fresh()->cancel_reason)->toBe(TaskCancelReason::NoStart)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1);
});

it('follows timers.no_start_min_hours', function () {
    W::setSetting('timers', 'no_start_min_hours', 5);
    $w = noStartWorld(4, now()->subHours(3));
    $expected = $w['task']->accepted_at->copy()->addHours(5)->utc()->toIso8601ZuluString();

    $response = T::cancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_NEEDS_AGREEMENT');
    expect($response->json('errors'))->toBe(['no_start_at' => $expected]);
});

it('shows the poster no_start_cancel_at on an assigned task and nobody else', function () {
    $w = noStartWorld(5);
    $expected = $w['task']->accepted_at->copy()->addHours(48)->utc()->toIso8601ZuluString();

    expect(W::show($w['poster'], $w['task'])->assertOk()->json('data.no_start_cancel_at'))->toBe($expected)
        ->and(W::show($w['worker'], $w['task'])->assertOk()->json('data'))->not->toHaveKey('no_start_cancel_at');
});

it('shows the deadline as no_start_cancel_at when it comes first', function () {
    $deadline = now()->addHours(3)->startOfSecond();
    $w = noStartWorld(1, $deadline);

    expect(W::show($w['poster'], $w['task'])->json('data.no_start_cancel_at'))->toBe($deadline->copy()->utc()->toIso8601ZuluString());
});

it('gives the poster a null no_start_cancel_at on any status but assigned (:dataset)', function (string $status) {
    $w = noStartWorld(5);
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status]);

    $data = W::show($w['poster'], $w['task'])->assertOk()->json('data');

    expect($data)->toHaveKey('no_start_cancel_at')
        ->and($data['no_start_cancel_at'])->toBeNull();
})->with(['in_progress', 'proof_submitted', 'completed', 'cancelled']);

it('refuses an in_progress task with 409 INVALID_TRANSITION', function () {
    [$poster, $worker] = R::pair();
    $task = W::started($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['accepted_at' => now()->subDays(3)]);

    $response = T::cancel($poster, $task);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => 'in_progress'])
        ->and(T::ledgerGroups($task, 'refund'))->toBe(0);
});

it('refuses the worker with 403 and a stranger with 404', function () {
    $w = noStartWorld();

    T::cancel($w['worker'], $w['task'])->assertForbidden();
    assertErrorShape(T::cancel(A::worker(), $w['task']), 404, 'NOT_FOUND');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED', function () {
    $w = noStartWorld();
    R::suspend($w['poster']);

    assertErrorShape(T::cancel($w['poster'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    expect(T::ledgerGroups($w['task'], 'refund'))->toBe(0);
});

it('answers a second cancel with 200 and refunds once', function () {
    $w = noStartWorld();
    $first = T::cancel($w['poster'], $w['task'])->assertOk();
    $before = WF::state();

    $second = T::cancel($w['poster'], $w['task'])->assertOk();

    expect($second->json('data.cancelled_at'))->toBe($first->json('data.cancelled_at'))
        ->and($second->json('data.cancel_reason'))->toBe('no_start')
        ->and(WF::state())->toBe($before)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(A::noticeCount($w['worker'], 'cancelled'))->toBe(1);
});

it('lets the worker start after no_start_cancel_at while the poster has not cancelled, and the cancel then answers 409', function () {
    $w = noStartWorld(50);

    W::startNear($w['worker'], $w['task'])->assertOk();
    $response = T::cancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(0);
});

it('clears a pending cancel request', function () {
    $w = noStartWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['cancel_requested_by' => $w['worker']->id, 'cancel_requested_at' => now()]);

    T::cancel($w['poster'], $w['task'])->assertOk();

    expect($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and($w['task']->fresh()->cancel_requested_at)->toBeNull();
});
