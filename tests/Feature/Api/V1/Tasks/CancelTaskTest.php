<?php

use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\LedgerEntry;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::bootApi('tasks.cancel', 'tasks.store'));

it('cancels an open task, refunds the whole escrow and returns the cancelled task', function () {
    $task = T::lockedTask(points: 300);
    $poster = $task->poster;

    $response = T::cancel($poster, $task)->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['ulid'])->toBe($task->ulid)
        ->and($data['status'])->toBe('cancelled')
        ->and($data['cancel_reason'])->toBe('poster_cancelled')
        ->and($data['cancelled_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($data['applications_open'])->toBeFalse()
        ->and($data['my_role'])->toBe('poster');
    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->cancel_reason)->toBe(TaskCancelReason::PosterCancelled)
        ->and($fresh->cancelled_at)->not->toBeNull()
        ->and($fresh->applications_open)->toBeFalse()
        ->and($fresh->applications_closed_reason)->toBeNull()
        ->and($fresh->version)->toBe($task->version + 1);
});

it('writes one balanced refund group keyed settle:task:{id}:1 and :2 and restores the balances', function () {
    $task = T::lockedTask(points: 300);
    $poster = $task->poster;
    expect(W::wallet($poster)->available)->toBe(700)->and(W::wallet($poster)->locked)->toBe(300);

    T::cancel($poster, $task)->assertOk();

    $rows = LedgerEntry::query()->where('task_id', $task->id)->where('type', 'refund')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('group_ulid')->unique())->toHaveCount(1)
        ->and((int) $rows->sum('amount'))->toBe(0)
        ->and($rows->pluck('idempotency_key')->all())->toBe(["settle:task:{$task->id}:1", "settle:task:{$task->id}:2"])
        ->and(T::ledgerLegs($task, 'refund'))->toBe([[$poster->id, 'locked', -300], [$poster->id, 'available', 300]])
        ->and(W::wallet($poster)->available)->toBe(1000)
        ->and(W::wallet($poster)->locked)->toBe(0);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('refunds a held task the same way', function () {
    $task = T::lockedTask(points: 300, attributes: ['moderation' => TaskModeration::Held]);

    T::cancel($task->poster, $task)->assertOk();

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(T::ledgerLegs($task, 'refund'))->toBe([[$task->poster_id, 'locked', -300], [$task->poster_id, 'available', 300]])
        ->and(W::wallet($task->poster_id)->available)->toBe(1000);
});

it('refunds an open task whose deadline has passed in full', function () {
    $task = T::lockedTask(points: 300, attributes: ['deadline_at' => now()->subDay()]);

    T::cancel($task->poster, $task)->assertOk();

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(W::wallet($task->poster_id)->available)->toBe(1000)
        ->and(W::wallet($task->poster_id)->locked)->toBe(0);
});

// Phase 7 (plan task 10): an assigned task is the no-start cancel (NoStartCancelTest), so it left this dataset.
it('refuses every status other than open and assigned with 409 INVALID_TRANSITION and writes nothing (:dataset)', function (TaskStatus $status) {
    $task = T::lockedTask(points: 300, attributes: ['status' => $status, 'worker_id' => T::viewer()->id]);
    $before = W::state();

    $response = T::cancel($task->poster, $task);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and(W::state())->toBe($before)
        ->and($task->fresh()->status)->toBe($status)
        ->and($task->fresh()->version)->toBe($task->version);
})->with([TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Disputed, TaskStatus::Completed]);

it('answers a second cancel by the poster with 200 and writes nothing more', function () {
    $task = T::lockedTask(points: 300);
    $first = T::cancel($task->poster, $task)->assertOk();
    $after = $task->fresh();
    $before = W::state();

    $second = T::cancel($task->poster, $task)->assertOk();

    expect($second->json('data.status'))->toBe('cancelled')
        ->and($second->json('data.cancelled_at'))->toBe($first->json('data.cancelled_at'))
        ->and(W::state())->toBe($before)
        ->and($task->fresh()->version)->toBe($after->version)
        ->and(T::ledgerGroups($task, 'refund'))->toBe(1);
});

it('refuses a task cancelled for another reason with 409 INVALID_TRANSITION', function () {
    $task = T::lockedTask(points: 300, attributes: ['status' => TaskStatus::Cancelled, 'cancel_reason' => TaskCancelReason::Expired, 'cancelled_at' => now()]);

    $response = T::cancel($task->poster, $task);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors.status'))->toBe('cancelled');
});

it('refuses a user who is not the poster with 403', function () {
    $task = T::lockedTask(points: 300);
    $stranger = T::viewer();
    $before = W::state();

    T::cancel($stranger, $task)->assertForbidden();

    expect($task->fresh()->status)->toBe(TaskStatus::Open)->and(W::state())->toBe($before);
});

it('refuses the accepted worker with 403', function () {
    $worker = T::viewer();
    $task = T::lockedTask(points: 300, attributes: ['status' => TaskStatus::Assigned, 'worker_id' => $worker->id]);

    T::cancel($worker, $task)->assertForbidden();
});

it('answers 404 to a stranger on a held task and to an unknown task', function () {
    $held = T::lockedTask(points: 300, attributes: ['moderation' => TaskModeration::Held]);
    $stranger = T::viewer();

    T::cancel($stranger, $held)->assertNotFound();
    T::cancel($stranger, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
    expect($held->fresh()->status)->toBe(TaskStatus::Open);
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED and keeps the escrow', function () {
    $task = T::lockedTask(points: 300);
    $task->poster->forceFill(['status' => UserStatus::Suspended])->save();
    $before = W::state();

    assertErrorShape(T::cancel($task->poster, $task), 403, 'ACCOUNT_SUSPENDED');

    expect($task->fresh()->status)->toBe(TaskStatus::Open)->and(W::state())->toBe($before);
});

it('does not count a cancelled open task in the poster tasks_cancelled stat', function () {
    $task = T::lockedTask(points: 300);

    T::cancel($task->poster, $task)->assertOk();

    expect((int) DB::table('user_stats')->where('user_id', $task->poster_id)->value('tasks_cancelled'))->toBe(0);
});

it('frees a slot of the open task limit', function () {
    $poster = T::poster(2000);
    $tasks = collect(range(1, 5))->map(fn () => T::lockedTask($poster, 50));
    assertErrorShape(T::post($poster, T::payload(['points' => 50])), 409, 'LIMIT_REACHED');

    T::cancel($poster, $tasks->first())->assertOk();

    T::post($poster, T::payload(['points' => 50]))->assertCreated();
});

it('requires authentication', function () {
    $task = T::task(T::poster(0));

    $this->postJson("/api/v1/tasks/{$task->ulid}/cancel")->assertUnauthorized();
    expect(Task::query()->find($task->id)->status)->toBe(TaskStatus::Open);
});
