<?php

use App\Enums\ApplicationStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8 and Q14: only the poster and the current worker reach the chat;
| each pairing sees only its own messages, so a worker who dropped out loses
| the thread at once and the next worker starts with an empty one.
*/

beforeEach(fn () => W::boot('tasks.messages.index', 'tasks.messages.store', 'tasks.messages.read'));

/**
 * A task whose first worker wrote with the poster, dropped out, and a second worker now holds it.
 *
 * @return array{poster: User, old: User, new: User, task: Task, oldUlids: list<string>, newUlids: list<string>}
 */
function pairingWorld(): array
{
    [$poster, $old] = W::pair();
    $new = A::worker();
    $task = W::assigned($poster, $old);
    $oldUlids = [W::chat($task, $old, 'Old worker here')->ulid, W::chat($task, $poster, 'Old pairing reply')->ulid];
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $old->id]);
    DB::table('tasks')->where('id', $task->id)->update(['worker_id' => $new->id]);
    $task = $task->fresh();
    $newUlids = [W::chat($task, $new, 'New worker here')->ulid, W::chat($task, $poster, 'New pairing reply')->ulid];

    return ['poster' => $poster, 'old' => $old, 'new' => $new, 'task' => $task, 'oldUlids' => $oldUlids, 'newUlids' => $newUlids];
}

it('answers 404 to a stranger and a not selected applicant of an assigned task on every chat endpoint (:dataset)', function (string $who) {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    $viewer = A::worker();

    if ($who === 'not selected applicant') {
        A::application($task, $viewer, ['status' => ApplicationStatus::NotSelected]);
    }

    assertErrorShape(W::messages($viewer, $task), 404, 'NOT_FOUND');
    assertErrorShape(W::say($viewer, $task, 'Hello'), 404, 'NOT_FOUND');
    assertErrorShape(W::markRead($viewer, $task), 404, 'NOT_FOUND');
    expect(DB::table('chat_messages')->count())->toBe(0);
})->with(['stranger', 'not selected applicant']);

it('answers 403 to a stranger and an applicant of an open task', function () {
    $task = A::task(T::poster(0));
    $applicant = A::worker();
    A::application($task, $applicant);

    foreach ([A::worker(), $applicant] as $viewer) {
        assertErrorShape(W::messages($viewer, $task), 403, 'FORBIDDEN');
        assertErrorShape(W::say($viewer, $task, 'Hello'), 403, 'FORBIDDEN');
    }
});

it('answers 404 for an unknown task', function () {
    assertErrorShape(W::messages(A::worker(), '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
});

it('cuts the released worker off at once on every chat endpoint', function () {
    $w = pairingWorld();

    assertErrorShape(W::messages($w['old'], $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(W::say($w['old'], $w['task'], 'Hello?'), 404, 'NOT_FOUND');
    assertErrorShape(W::markRead($w['old'], $w['task']), 404, 'NOT_FOUND');
});

it('shows the new worker only the messages of the new pairing', function () {
    $w = pairingWorld();

    $response = W::messages($w['new'], $w['task'])->assertOk();

    expect(array_column($response->json('data'), 'ulid'))->toBe(array_reverse($w['newUlids']))
        ->and((string) $response->getContent())->not->toContain('Old worker here')->not->toContain('Old pairing reply');
});

it('shows the poster only the messages of the current pairing', function () {
    $w = pairingWorld();

    $response = W::messages($w['poster'], $w['task'])->assertOk();

    expect(array_column($response->json('data'), 'ulid'))->toBe(array_reverse($w['newUlids']));
});

it('stores a new message under the current worker of the task', function () {
    $w = pairingWorld();

    $ulid = W::say($w['poster'], $w['task'], 'Para sa bagong worker')->assertCreated()->json('data.ulid');

    expect((int) DB::table('chat_messages')->where('ulid', $ulid)->value('worker_id'))->toBe($w['new']->id);
});

it('counts unread messages of the current pairing only', function () {
    $w = pairingWorld();

    expect(W::messages($w['new'], $w['task'])->json('meta.unread_count'))->toBe(1)
        ->and(W::messages($w['poster'], $w['task'])->json('meta.unread_count'))->toBe(1);
});

it('refuses a read marker pointing at a message of the old pairing', function () {
    $w = pairingWorld();

    AuthFixtures::assertValidationError(W::markRead($w['poster'], $w['task'], $w['oldUlids'][1]), 'up_to');
});

it('never shows numeric ids, paths, flags or the sender id in a chat response', function () {
    $w = pairingWorld();

    W::assertPrivate(W::messages($w['poster'], $w['task'])->assertOk());
    W::assertPrivate(W::say($w['new'], $w['task'], 'Hello')->assertCreated());
    W::assertPrivate(W::markRead($w['new'], $w['task'])->assertOk());
});
