<?php

use App\Enums\ModerationAction;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8: GET and POST /tasks/{ulid}/messages (text). Images live in
| ChatImageTest, read markers in ChatReadTest, the pairing rules in ChatPrivacyTest.
*/

beforeEach(fn () => W::boot('tasks.messages.index', 'tasks.messages.store', 'tasks.messages.read'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function chatApiWorld(TaskStatus $status = TaskStatus::Assigned): array
{
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh()];
}

it('sends a text message with 201 and exactly the chat message keys', function () {
    $w = chatApiWorld();

    $response = W::say($w['worker'], $w['task'], 'Andito na po ako sa gate.')->assertCreated();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(W::CHAT_MESSAGE_KEYS)
        ->and($data['ulid'])->toBe(DB::table('chat_messages')->value('ulid'))
        ->and($data['from'])->toBe('worker')
        ->and($data['type'])->toBe('text')
        ->and($data['body'])->toBe('Andito na po ako sa gate.')
        ->and($data['image_url'])->toBeNull()
        ->and($data['created_at'])->toMatch(AuthFixtures::ISO_Z);
    W::assertPrivate($response);
});

it('returns the masked body and stores only the masked text', function () {
    $w = chatApiWorld();

    $response = W::say($w['poster'], $w['task'], 'Text me 0917 000 1234 po')->assertCreated();

    expect($response->json('data.body'))->toBe('Text me [number hidden] po')
        ->and(DB::table('chat_messages')->value('body'))->toBe('Text me [number hidden] po')
        ->and((string) $response->getContent())->not->toContain('flagged');
});

it('lets both sides send while the task is :dataset', function (TaskStatus $status) {
    $w = chatApiWorld($status);

    W::say($w['poster'], $w['task'], 'Poster here')->assertCreated();
    W::say($w['worker'], $w['task'], 'Worker here')->assertCreated();
})->with([TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted]);

it('lets both sides send 6 days after completion', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 6);

    W::say($poster, $task, 'Salamat po!')->assertCreated();
    W::say($worker, $task, 'Walang anuman po.')->assertCreated();
});

it('refuses a message on an open task with 409 CHAT_NOT_OPEN', function () {
    $poster = T::poster(0);
    $task = A::task($poster);

    assertErrorShape(W::say($poster, $task, 'Hello'), 409, 'CHAT_NOT_OPEN');
    expect(DB::table('chat_messages')->count())->toBe(0);
});

it('refuses a message 7 days after completion with 409 CHAT_LOCKED and locked_at, but still lists the chat', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 8);
    W::chat($task, $worker, 'Salamat po!');
    $lockedAt = $task->completed_at->copy()->addDays(7)->utc()->toIso8601ZuluString();

    $response = W::say($poster, $task, 'Hello?');

    assertErrorShape($response, 409, 'CHAT_LOCKED');
    expect($response->json('errors'))->toBe(['locked_at' => $lockedAt]);
    $list = W::messages($worker, $task)->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('meta.locked_at'))->toBe($lockedAt);
});

it('lists the messages newest first with the chat meta keys', function () {
    $w = chatApiWorld();
    W::chat($w['task'], $w['poster'], 'Una', ['created_at' => now()->subMinutes(3)]);
    W::chat($w['task'], $w['worker'], 'Ikalawa', ['created_at' => now()->subMinutes(2)]);
    W::chat($w['task'], null, 'Ben started the task.', ['created_at' => now()->subMinute()]);

    $response = W::messages($w['poster'], $w['task'])->assertOk();

    $data = $response->json('data');
    expect(array_column($data, 'body'))->toBe(['Ben started the task.', 'Ikalawa', 'Una'])
        ->and(array_column($data, 'from'))->toBe(['system', 'worker', 'poster'])
        ->and(array_column($data, 'type'))->toBe(['system', 'text', 'text'])
        ->and(array_keys($response->json('meta')))->toEqualCanonicalizing(W::CHAT_META_KEYS)
        ->and($response->json('meta.per_page'))->toBe(30)
        ->and($response->json('meta.locked_at'))->toBeNull()
        ->and($response->json('meta.next_cursor'))->toBeNull();
    T::assertItemKeys($response, W::CHAT_MESSAGE_KEYS);
    W::assertPrivate($response);
});

it('pages 3 at a time over 7 messages without a gap or duplicate', function () {
    $w = chatApiWorld();
    $ulids = [];
    foreach (range(1, 7) as $i) {
        $ulids[] = W::chat($w['task'], $i % 2 ? $w['poster'] : $w['worker'], "Mensahe {$i}")->ulid;
    }

    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $response = W::messages($w['worker'], $w['task'], array_filter(['per_page' => 3, 'cursor' => $cursor]))->assertOk();
        $seen = [...$seen, ...array_column($response->json('data'), 'ulid')];
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toBe(array_reverse($ulids))
        ->and($pages)->toBe(3);
});

it('refuses the cursor of the other viewer and a tampered cursor with 422', function () {
    $w = chatApiWorld();
    foreach (range(1, 4) as $i) {
        W::chat($w['task'], $w['poster'], "Mensahe {$i}");
    }
    $cursor = W::messages($w['poster'], $w['task'], ['per_page' => 2])->json('meta.next_cursor');

    AuthFixtures::assertValidationError(W::messages($w['worker'], $w['task'], ['per_page' => 2, 'cursor' => $cursor]), 'cursor');
    AuthFixtures::assertValidationError(W::messages($w['poster'], $w['task'], ['per_page' => 2, 'cursor' => 'x'.$cursor]), 'cursor');
});

it('refuses per_page outside 1 to 50 with 422 (:dataset)', function (int $perPage) {
    $w = chatApiWorld();

    AuthFixtures::assertValidationError(W::messages($w['poster'], $w['task'], ['per_page' => $perPage]), 'per_page');
})->with([0, 51]);

it('refuses an empty body with no image, and a body over 1000 characters, with 422 on body (:dataset)', function (array $payload) {
    $w = chatApiWorld();

    AuthFixtures::assertValidationError(W::send($w['worker'], $w['task'], $payload), 'body');
    expect(DB::table('chat_messages')->count())->toBe(0);
})->with([
    'nothing' => [[]],
    'empty body' => [['body' => '']],
    '1001 characters' => [['body' => str_repeat('a', 1001)]],
    'invisible characters' => [['body' => "Hello\u{200B}world"]],
]);

it('accepts a body of exactly 1000 characters', function () {
    $w = chatApiWorld();

    W::say($w['worker'], $w['task'], str_repeat('Opo. ', 200))->assertCreated();
});

it('refuses a body with a block word with 422 CONTENT_BLOCKED on body and stores nothing', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block]);
    $w = chatApiWorld();

    A::assertBlocked(W::say($w['worker'], $w['task'], 'May forbiddenword dito'), 'body');
    expect(DB::table('chat_messages')->count())->toBe(0);
});

it('refuses a suspended sender with 403 ACCOUNT_SUSPENDED but lets them read', function () {
    $w = chatApiWorld();
    $w['worker']->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(W::say($w['worker'], $w['task'], 'Hello'), 403, 'ACCOUNT_SUSPENDED');
    W::messages($w['worker'], $w['task'])->assertOk();
});

it('answers 401 without a token on every chat endpoint', function () {
    $w = chatApiWorld();
    $uri = "/api/v1/tasks/{$w['task']->ulid}/messages";

    A::guest()->getJson($uri)->assertUnauthorized();
    A::guest()->postJson($uri, ['body' => 'Hello'])->assertUnauthorized();
    A::guest()->postJson("{$uri}/read")->assertUnauthorized();
});

it('ignores a client-sent type, sender or flagged and derives them on the server', function () {
    $w = chatApiWorld();

    $response = A::call($w['worker'], 'POST', "/api/v1/tasks/{$w['task']->ulid}/messages", ['body' => 'Hello po', 'type' => 'system', 'flagged' => true, 'sender_id' => $w['poster']->id, 'from' => 'poster'])->assertCreated();

    $row = DB::table('chat_messages')->sole();
    expect($response->json('data.from'))->toBe('worker')
        ->and($row->type)->toBe('text')
        ->and((int) $row->sender_id)->toBe($w['worker']->id)
        ->and((bool) $row->flagged)->toBeFalse();
});

it('moves no points and changes no standing or task version', function () {
    $w = chatApiWorld();
    $before = WalletFixtures::state();
    $version = $w['task']->version;

    W::say($w['worker'], $w['task'], 'Hello')->assertCreated();

    expect(WalletFixtures::state())->toBe($before)
        ->and($w['task']->fresh()->version)->toBe($version)
        ->and(A::standing($w['worker']))->toBe(100);
});
