<?php

use App\Enums\TaskCancelReason;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 11 (Q1, Q2, Q4): either party of an assigned task asks to
| cancel; the other accepts (full refund, the poster loses 10 standing
| whoever asked) or declines; the asker can withdraw; Start clears a pending
| request. Requests change no version; the accepted cancel bumps it once.
*/

beforeEach(fn () => R::boot('tasks.cancel-request.store', 'tasks.cancel-request.accept', 'tasks.cancel-request.destroy', 'tasks.start', 'tasks.dispute'));

/**
 * Ana's 300-point task with Ben picked an hour ago.
 *
 * @return array{poster: User, worker: User, task: Task}
 */
function mutualWorld(): array
{
    [$poster, $worker] = R::pair();

    return ['poster' => $poster, 'worker' => $worker, 'task' => R::acceptedAgo($poster, $worker, 1)];
}

it('records the poster\'s request without a version bump and shows it to both parties', function () {
    $w = mutualWorld();
    $this->freezeSecond();

    $response = R::requestCancel($w['poster'], $w['task']);

    $response->assertOk();
    $fresh = $w['task']->fresh();
    expect($response->json('data.cancel_request'))->toBe(['requested_by' => 'poster', 'requested_at' => now()->utc()->toIso8601ZuluString(), 'cooldown_until' => null])
        ->and($fresh->status)->toBe(TaskStatus::Assigned)
        ->and($fresh->version)->toBe($w['task']->version)
        ->and($fresh->cancel_requested_by)->toBe($w['poster']->id)
        ->and(Carbon::parse($fresh->cancel_requested_at)->equalTo(now()))->toBeTrue();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $block = W::show($viewer, $w['task'])->assertOk()->json('data.cancel_request');
        expect(array_keys($block))->toEqualCanonicalizing(R::CANCEL_REQUEST_KEYS)
            ->and($block['requested_by'])->toBe('poster');
    }
});

it('tells the worker with cancel_requested, as a row and a push, and writes a system message', function () {
    $w = mutualWorld();
    W::devices($w['worker'], 1);

    R::requestCancel($w['poster'], $w['task'])->assertOk();

    expect(A::notices($w['worker'], 'cancel_requested'))->toHaveCount(1)
        ->and(A::notices($w['worker'], 'cancel_requested')[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(W::pushKinds($w['worker']))->toBe(['cancel_requested'])
        ->and(A::noticeCount($w['poster']))->toBe(0)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->value('body'))->toBe('Ana asked to cancel the task.');
});

it('cancels when the worker accepts the poster\'s request: mutual, one refund, poster standing 100 to 90 and told', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    W::devices($w['poster'], 1);

    $response = R::acceptCancel($w['worker'], $w['task']);

    $response->assertOk();
    $fresh = $w['task']->fresh();
    expect($response->json('data.status'))->toBe('cancelled')
        ->and($response->json('data.cancel_request'))->toBeNull()
        ->and($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBe(TaskCancelReason::Mutual)
        ->and($fresh->cancelled_at)->not->toBeNull()
        ->and($fresh->version)->toBe($w['task']->version + 1)
        ->and($fresh->cancel_requested_by)->toBeNull()
        ->and($fresh->cancel_requested_at)->toBeNull()
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(WF::wallet($w['poster'])->available)->toBe(1000)
        ->and(WF::wallet($w['poster'])->locked)->toBe(0)
        ->and(A::standing($w['poster']))->toBe(90)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and(A::noticeCount($w['poster'], 'standing_lowered'))->toBe(1)
        ->and(A::noticeCount($w['poster'], 'cancelled'))->toBe(1)
        ->and(A::noticeCount($w['worker'], 'cancelled'))->toBe(0)
        ->and(W::pushKinds($w['poster']))->toContain('cancelled', 'standing_lowered');
    W::assertGroupsBalanced($w['task']);
    W::assertLedgerClean();
    R::assertTaskTrustInvariants($fresh);
});

it('costs the poster 10 standing when the worker asked and the poster accepted (Q2)', function () {
    $w = mutualWorld();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    expect(A::noticeCount($w['poster'], 'cancel_requested'))->toBe(1);

    R::acceptCancel($w['poster'], $w['task'])->assertOk();

    expect($w['task']->fresh()->cancel_reason)->toBe(TaskCancelReason::Mutual)
        ->and(A::standing($w['poster']))->toBe(90)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and(A::noticeCount($w['worker'], 'cancelled'))->toBe(1)
        ->and(A::noticeCount($w['poster'], 'standing_lowered'))->toBe(1)
        ->and(A::dropouts($w['worker']))->toBe(0)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1);
});

it('answers a repeated accept with the cancelled task and writes nothing', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    R::acceptCancel($w['worker'], $w['task'])->assertOk();
    $messages = DB::table('chat_messages')->where('task_id', $w['task']->id)->count();

    $response = R::acceptCancel($w['worker'], $w['task']);

    $response->assertOk();
    expect($response->json('data.status'))->toBe('cancelled')
        ->and($w['task']->fresh()->cancel_reason)->toBe(TaskCancelReason::Mutual)
        ->and($w['task']->fresh()->version)->toBe($w['task']->version + 1)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(1)
        ->and(WF::wallet($w['poster'])->available)->toBe(1000)
        ->and(A::standing($w['poster']))->toBe(90)
        ->and(A::noticeCount($w['poster'], 'standing_lowered'))->toBe(1)
        ->and(A::noticeCount($w['poster'], 'cancelled'))->toBe(1)
        ->and(A::noticeCount($w['worker'], 'cancelled'))->toBe(0)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->count())->toBe($messages);
    W::assertLedgerClean();
});

it('takes the pin from the worker at once on a mutual cancel', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    R::acceptCancel($w['worker'], $w['task'])->assertOk();

    expect(DB::table('task_locations')->where('task_id', $w['task']->id)->value('hidden_at'))->not->toBeNull()
        ->and(W::show($w['worker'], $w['task'])->assertOk()->json('data'))->not->toHaveKey('location');
});

it('refuses the requester accepting their own request with 409 INVALID_TRANSITION', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    assertErrorShape(R::acceptCancel($w['poster'], $w['task']), 409, 'INVALID_TRANSITION');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(0);
});

it('refuses an accept with nothing pending with 409 INVALID_TRANSITION', function () {
    $w = mutualWorld();

    assertErrorShape(R::acceptCancel($w['worker'], $w['task']), 409, 'INVALID_TRANSITION');
});

it('answers a second request by the same side with 200 and sends nothing more', function () {
    $w = mutualWorld();
    $first = R::requestCancel($w['poster'], $w['task'])->assertOk();
    $this->travel(5)->minutes();

    $second = R::requestCancel($w['poster'], $w['task'])->assertOk();

    expect($second->json('data.cancel_request'))->toBe($first->json('data.cancel_request'))
        ->and(A::noticeCount($w['worker'], 'cancel_requested'))->toBe(1)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->count())->toBe(1);
});

it('refuses a request by the other side while one is pending with 409 CANCEL_REQUEST_PENDING', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    $response = R::requestCancel($w['worker'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_REQUEST_PENDING');
    expect($response->json('errors'))->toBe(['requested_by' => 'poster'])
        ->and($w['task']->fresh()->cancel_requested_by)->toBe($w['poster']->id);
});

it('clears the request when the other side declines, with a system message and no notification', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    $notices = A::noticeCount(null);

    $response = R::dropCancel($w['worker'], $w['task'])->assertOk();

    expect($response->json('data.cancel_request'))->toBeNull()
        ->and($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and($w['task']->fresh()->cancel_requested_at)->toBeNull()
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::Assigned)
        ->and($w['task']->fresh()->version)->toBe($w['task']->version)
        ->and(A::noticeCount(null))->toBe($notices)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->count())->toBe(2);
});

it('clears the request when the requester withdraws it', function () {
    $w = mutualWorld();
    R::requestCancel($w['worker'], $w['task'])->assertOk();

    R::dropCancel($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and(W::show($w['poster'], $w['task'])->json('data.cancel_request'))->toBeNull();
    assertErrorShape(R::acceptCancel($w['poster'], $w['task']), 409, 'INVALID_TRANSITION');
});

it('refuses the requester asking again for 12 hours after withdrawing, with 409 CANCEL_REQUEST_COOLDOWN and retry_at, writing nothing', function () {
    $w = mutualWorld();
    $this->freezeSecond();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    R::dropCancel($w['poster'], $w['task'])->assertOk();
    $retryAt = now()->addHours(12)->utc()->toIso8601ZuluString();
    $notices = A::noticeCount(null);
    $messages = DB::table('chat_messages')->where('task_id', $w['task']->id)->count();

    $response = R::requestCancel($w['poster'], $w['task']);

    assertErrorShape($response, 409, 'CANCEL_REQUEST_COOLDOWN');
    expect($response->json('errors'))->toBe(['retry_at' => $retryAt])
        ->and($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and(A::noticeCount(null))->toBe($notices)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->count())->toBe($messages);
});

it('refuses the requester asking again after the other side declined, and lets the other side ask', function () {
    $w = mutualWorld();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    R::dropCancel($w['poster'], $w['task'])->assertOk();

    assertErrorShape(R::requestCancel($w['worker'], $w['task']), 409, 'CANCEL_REQUEST_COOLDOWN');

    R::requestCancel($w['poster'], $w['task'])->assertOk();
    expect($w['task']->fresh()->cancel_requested_by)->toBe($w['poster']->id);
});

it('lets the requester ask again once the 12 hours have passed', function () {
    $w = mutualWorld();
    $this->freezeSecond();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    R::dropCancel($w['worker'], $w['task'])->assertOk();

    $this->travel(12 * 60 * 60 - 1)->seconds();
    assertErrorShape(R::requestCancel($w['worker'], $w['task']), 409, 'CANCEL_REQUEST_COOLDOWN');

    $this->travel(1)->seconds();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    expect($w['task']->fresh()->cancel_requested_by)->toBe($w['worker']->id)
        ->and(A::noticeCount($w['poster'], 'cancel_requested'))->toBe(2);
});

it('follows timers.cancel_request_cooldown_hours', function () {
    W::setSetting('timers', 'cancel_request_cooldown_hours', 1);
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    R::dropCancel($w['poster'], $w['task'])->assertOk();

    $this->travel(61)->minutes();

    R::requestCancel($w['poster'], $w['task'])->assertOk();
});

it('shows the asker its own cooldown_until after withdrawing, and the other party a null block', function () {
    $w = mutualWorld();
    $this->freezeSecond();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    $response = R::dropCancel($w['poster'], $w['task'])->assertOk();

    $block = ['requested_by' => null, 'requested_at' => null, 'cooldown_until' => now()->addHours(12)->utc()->toIso8601ZuluString()];
    expect($response->json('data.cancel_request'))->toBe($block)
        ->and(W::show($w['poster'], $w['task'])->json('data.cancel_request'))->toBe($block)
        ->and(W::show($w['worker'], $w['task'])->json('data.cancel_request'))->toBeNull();
});

it('shows the declined side its cooldown_until and never the other side\'s', function () {
    $w = mutualWorld();
    $this->freezeSecond();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    R::dropCancel($w['poster'], $w['task'])->assertOk();
    $workerUntil = now()->addHours(12)->utc()->toIso8601ZuluString();

    expect(W::show($w['worker'], $w['task'])->json('data.cancel_request'))->toBe(['requested_by' => null, 'requested_at' => null, 'cooldown_until' => $workerUntil])
        ->and(W::show($w['poster'], $w['task'])->json('data.cancel_request'))->toBeNull();

    $this->travel(1)->hours();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    expect(W::show($w['worker'], $w['task'])->json('data.cancel_request'))->toBe(['requested_by' => 'poster', 'requested_at' => now()->utc()->toIso8601ZuluString(), 'cooldown_until' => $workerUntil])
        ->and(W::show($w['poster'], $w['task'])->json('data.cancel_request'))->toBe(['requested_by' => 'poster', 'requested_at' => now()->utc()->toIso8601ZuluString(), 'cooldown_until' => null]);
});

it('drops cooldown_until once the cooldown has passed', function () {
    $w = mutualWorld();
    $this->freezeSecond();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    R::dropCancel($w['worker'], $w['task'])->assertOk();

    $this->travel(12 * 60 * 60 - 1)->seconds();
    expect(W::show($w['worker'], $w['task'])->json('data.cancel_request.cooldown_until'))->toBe(now()->addSecond()->utc()->toIso8601ZuluString());

    $this->travel(1)->seconds();
    expect(W::show($w['worker'], $w['task'])->json('data.cancel_request'))->toBeNull()
        ->and(W::show($w['poster'], $w['task'])->json('data.cancel_request'))->toBeNull();
});

it('gives non-parties a null cancel_request even while both sides have a cooldown', function () {
    $this->freezeSecond();
    $task = A::lockedTask(T::poster(1000));
    $applicant = A::worker();
    A::application($task, $applicant);
    DB::table('tasks')->where('id', $task->id)->update([
        'poster_cancel_cooldown_until' => now()->addHours(6),
        'worker_cancel_cooldown_until' => now()->addHours(6),
    ]);

    foreach ([A::worker(), $applicant] as $viewer) {
        $data = W::show($viewer, $task)->assertOk()->json('data');
        expect($data)->toHaveKey('cancel_request')
            ->and($data['cancel_request'])->toBeNull();
    }

    expect(W::show($task->poster, $task)->json('data.cancel_request.cooldown_until'))->toBe(now()->addHours(6)->utc()->toIso8601ZuluString());
});

it('clears both cooldowns when the worker drops out and the task reopens', function () {
    $w = mutualWorld();
    R::requestCancel($w['worker'], $w['task'])->assertOk();
    R::dropCancel($w['worker'], $w['task'])->assertOk();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    R::dropCancel($w['poster'], $w['task'])->assertOk();

    A::dropout($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Open)
        ->and($fresh->poster_cancel_cooldown_until)->toBeNull()
        ->and($fresh->worker_cancel_cooldown_until)->toBeNull();
});

it('clears a pending request when the worker starts, and the accept then answers 409', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    W::startNear($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress)
        ->and($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and($w['task']->fresh()->cancel_requested_at)->toBeNull();
    assertErrorShape(R::acceptCancel($w['worker'], $w['task']), 409, 'INVALID_TRANSITION');
    expect(T::ledgerGroups($w['task'], 'refund'))->toBe(0);
});

it('lets the worker drop out while a request is pending: a normal dropout, and the request is cleared', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();

    A::dropout($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Open)
        ->and($fresh->worker_id)->toBeNull()
        ->and($fresh->cancel_requested_by)->toBeNull()
        ->and($fresh->cancel_requested_at)->toBeNull()
        ->and(A::dropouts($w['worker']))->toBe(1)
        ->and(T::ledgerGroups($w['task'], 'refund'))->toBe(0);
});

it('clears a pending request when the poster opens a dispute', function () {
    $w = mutualWorld();
    R::requestCancel($w['worker'], $w['task'])->assertOk();

    R::dispute($w['poster'], $w['task'], ['reason' => 'no_show'])->assertCreated();

    expect($w['task']->fresh()->cancel_requested_by)->toBeNull()
        ->and($w['task']->fresh()->cancel_requested_at)->toBeNull();
});

it('refuses a request on a task that is :dataset with 409 INVALID_TRANSITION', function (string $status) {
    $w = mutualWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status]);

    foreach ([$w['poster'], $w['worker']] as $user) {
        $response = R::requestCancel($user, $w['task']);
        assertErrorShape($response, 409, 'INVALID_TRANSITION');
        expect($response->json('errors'))->toBe(['status' => $status]);
    }

    expect($w['task']->fresh()->cancel_requested_by)->toBeNull();
})->with(['in_progress', 'proof_submitted', 'disputed']);

it('refuses a request on an open task with 409 INVALID_TRANSITION', function () {
    $task = A::lockedTask(T::poster(1000));

    assertErrorShape(R::requestCancel($task->poster, $task), 409, 'INVALID_TRANSITION');
});

it('answers 404 to a stranger on all three endpoints', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    $stranger = A::worker();

    assertErrorShape(R::requestCancel($stranger, $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(R::acceptCancel($stranger, $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(R::dropCancel($stranger, $w['task']), 404, 'NOT_FOUND');
    expect($w['task']->fresh()->cancel_requested_by)->toBe($w['poster']->id);
});

it('refuses a suspended party with 403 ACCOUNT_SUSPENDED', function () {
    $w = mutualWorld();
    R::requestCancel($w['poster'], $w['task'])->assertOk();
    R::suspend($w['worker']);

    assertErrorShape(R::acceptCancel($w['worker'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    assertErrorShape(R::requestCancel($w['worker'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('gives the parties a null cancel_request when nothing is pending', function () {
    $w = mutualWorld();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $data = W::show($viewer, $w['task'])->assertOk()->json('data');
        expect($data)->toHaveKey('cancel_request')
            ->and($data['cancel_request'])->toBeNull();
    }
});

it('ignores a client-sent requested_by', function () {
    $w = mutualWorld();

    A::call($w['worker'], 'POST', '/api/v1/tasks/'.$w['task']->ulid.'/cancel-request', ['requested_by' => 'poster', 'cancel_requested_by' => $w['poster']->id])->assertOk();

    expect($w['task']->fresh()->cancel_requested_by)->toBe($w['worker']->id);
});

it('shares the task-work limiter of 30 an hour', function () {
    $w = mutualWorld();

    foreach (range(1, 30) as $i) {
        R::requestCancel($w['poster'], $w['task']);
    }

    AuthFixtures::assertThrottled(R::dropCancel($w['poster'], $w['task']));
    AuthFixtures::assertThrottled(W::startNear($w['poster'], $w['task']));
});
