<?php

use App\Enums\ModerationAction;
use App\Enums\TaskStatus;
use App\Events\ChatMessageSent;
use App\Exceptions\Domain\ChatLocked;
use App\Exceptions\Domain\ChatNotOpen;
use App\Exceptions\Domain\ContentBlocked;
use App\Models\ChatMessage;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use App\Services\ChatService;
use App\Services\ContactMasker;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7: ChatService (text path), the ChatMessageSent broadcast and the
| derived chat lock. The other half of the system() guard (no transaction)
| lives in tests/Concurrency, where no test transaction wraps the call.
*/

beforeEach(fn () => W::boot());

function chatService(): ChatService
{
    return app(ChatService::class);
}

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function chatWorld(TaskStatus $status = TaskStatus::Assigned): array
{
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    if ($status !== TaskStatus::Assigned) {
        DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);
    }

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh()];
}

it('stores a text message of the current pairing and returns it', function () {
    $w = chatWorld();

    $message = chatService()->post($w['worker'], $w['task'], 'Andito na po ako sa gate.', null);

    $row = DB::table('chat_messages')->sole();
    expect($message)->toBeInstanceOf(ChatMessage::class)
        ->and($row->body)->toBe('Andito na po ako sa gate.')
        ->and($row->type)->toBe('text')
        ->and((int) $row->sender_id)->toBe($w['worker']->id)
        ->and((int) $row->worker_id)->toBe($w['worker']->id)
        ->and((bool) $row->flagged)->toBeFalse()
        ->and($row->ulid)->toBe($message->ulid);
});

it('masks a phone number and flags the message, storing only the masked text', function () {
    $w = chatWorld();

    chatService()->post($w['poster'], $w['task'], 'Text me 0917 000 1234 po', null);

    $row = DB::table('chat_messages')->sole();
    expect($row->body)->toBe('Text me [number hidden] po')
        ->and((bool) $row->flagged)->toBeTrue()
        ->and(DB::table('chat_messages')->where('body', 'like', '%1234%')->count())->toBe(0);
});

it('masks links, emails and handles like the application messages (:dataset)', function (string $body, string $stored) {
    $w = chatWorld();

    chatService()->post($w['worker'], $w['task'], $body, null);

    expect(DB::table('chat_messages')->value('body'))->toBe($stored)
        ->and((bool) DB::table('chat_messages')->value('flagged'))->toBeTrue();
})->with([
    'link' => ['open fb.com/ben.s.dgte po', 'open [link hidden] po'],
    'email' => ['ben.s@gmail.com po', '[email hidden] po'],
    'handle' => ['my fb is juandc88', 'my fb is [contact hidden]'],
]);

it('masks a number split across two messages of the same sender, in the message that completes it', function () {
    $w = chatWorld();

    chatService()->post($w['worker'], $w['task'], '0917 00', null);
    chatService()->post($w['worker'], $w['task'], '01234 po', null);

    $rows = DB::table('chat_messages')->orderBy('id')->get();
    expect($rows[0]->body)->toBe('0917 00')
        ->and((bool) $rows[0]->flagged)->toBeFalse()
        ->and($rows[1]->body)->toBe('[number hidden] po')
        ->and((bool) $rows[1]->flagged)->toBeTrue();
});

it('never joins the other party digits into a number', function () {
    $w = chatWorld();

    chatService()->post($w['poster'], $w['task'], '0917 00', null);
    chatService()->post($w['worker'], $w['task'], '01234 po', null);

    expect(DB::table('chat_messages')->orderBy('id')->pluck('body')->all())->toBe(['0917 00', '01234 po']);
});

it('does not join digits the same sender wrote to an earlier pairing of the task', function () {
    [$poster, $old] = W::pair();
    $new = A::worker();
    $task = W::assigned($poster, $old);
    W::chat($task, $poster, '0917 00');
    DB::table('tasks')->where('id', $task->id)->update(['worker_id' => $new->id]);

    chatService()->post($poster, $task->fresh(), '01234 po', null);

    expect(DB::table('chat_messages')->orderByDesc('id')->value('body'))->toBe('01234 po');
});

it('joins only over the sender last 3 text bodies of the pairing', function () {
    $w = chatWorld();
    W::chat($w['task'], $w['worker'], '0917 00');
    foreach (['Opo', 'Sige po', 'Salamat'] as $body) {
        W::chat($w['task'], $w['worker'], $body);
    }

    chatService()->post($w['worker'], $w['task'], '01234 po', null);

    expect(DB::table('chat_messages')->orderByDesc('id')->value('body'))->toBe(
        (new ContactMasker)->maskAcross(['Opo', 'Sige po', 'Salamat'], '01234 po'),
    );
});

it('stores a message with a review word, flagged', function () {
    ModerationWord::factory()->create(['word' => 'reviewword', 'action' => ModerationAction::Review]);
    $w = chatWorld();

    chatService()->post($w['worker'], $w['task'], 'May reviewword dito', null);

    expect(DB::table('chat_messages')->value('body'))->toBe('May reviewword dito')
        ->and((bool) DB::table('chat_messages')->value('flagged'))->toBeTrue();
});

it('refuses a message with a block word with ContentBlocked on body, no row and no broadcast', function () {
    Event::fake([ChatMessageSent::class]);
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block]);
    $w = chatWorld();

    expect(fn () => chatService()->post($w['worker'], $w['task'], 'May forbiddenword dito', null))
        ->toThrow(fn (ContentBlocked $e) => expect($e->fields)->toBe(['body']));

    expect(DB::table('chat_messages')->count())->toBe(0);
    Event::assertNotDispatched(ChatMessageSent::class);
});

it('broadcasts ChatMessageSent once after commit on the private task channel as message.sent', function () {
    Event::fake([ChatMessageSent::class]);
    $w = chatWorld();

    DB::transaction(function () use ($w) {
        chatService()->post($w['poster'], $w['task'], 'See you at 9 AM.', null);
        Event::assertNotDispatched(ChatMessageSent::class);
    });

    Event::assertDispatchedTimes(ChatMessageSent::class, 1);
    Event::assertDispatched(ChatMessageSent::class, function (ChatMessageSent $event) use ($w) {
        $channels = (array) $event->broadcastOn();
        $payload = $event->broadcastWith();
        $json = (string) json_encode($payload);

        expect($channels)->toHaveCount(1)
            ->and($channels[0])->toBeInstanceOf(PrivateChannel::class)
            ->and($channels[0]->name)->toBe("private-task.{$w['task']->ulid}.{$w['worker']->ulid}")
            ->and($event->broadcastAs())->toBe('message.sent')
            ->and(array_keys($payload))->toEqualCanonicalizing(W::CHAT_MESSAGE_KEYS)
            ->and($payload['from'])->toBe('poster')
            ->and($payload['type'])->toBe('text')
            ->and($payload['body'])->toBe('See you at 9 AM.')
            ->and($payload['image_url'])->toBeNull();

        expect(array_values($payload))->not->toContain($w['task']->id)->not->toContain((string) $w['task']->id);
        // The numeric id as a whole JSON value anywhere, nested or quoted; a digit run inside a timestamp or the body text is not one.
        expect($json)->not->toMatch('/[:\[,]\s*"?'.$w['task']->id.'"?\s*[,\]}]/');

        foreach ([...T::SECRET_STRINGS, '"id"', 'worker_id', 'sender_id'] as $secret) {
            expect($json)->not->toContain($secret);
        }

        return true;
    });
});

it('queues the broadcast instead of sending it inside the request', function () {
    Event::fake([ChatMessageSent::class]);
    $w = chatWorld();

    chatService()->post($w['poster'], $w['task'], 'Hello', null);

    Event::assertDispatched(ChatMessageSent::class, fn (ChatMessageSent $event) => $event instanceof ShouldBroadcast
        && ! $event instanceof ShouldBroadcastNow);
});

it('broadcasts nothing and stores nothing when the surrounding transaction rolls back', function () {
    Event::fake([ChatMessageSent::class]);
    $w = chatWorld();

    try {
        DB::transaction(function () use ($w) {
            chatService()->post($w['poster'], $w['task'], 'Hello', null);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('chat_messages')->count())->toBe(0);
    Event::assertNotDispatched(ChatMessageSent::class);
});

it('refuses a message before a worker is picked with ChatNotOpen', function () {
    $poster = T::poster(0);
    $task = A::task($poster);

    expect(fn () => chatService()->post($poster, $task, 'Hello', null))->toThrow(ChatNotOpen::class)
        ->and(DB::table('chat_messages')->count())->toBe(0);
});

it('refuses a sender who is neither the poster nor the current worker', function () {
    $w = chatWorld();

    expect(fn () => chatService()->post(A::worker(), $w['task'], 'Hello', null))->toThrow(Exception::class)
        ->and(DB::table('chat_messages')->count())->toBe(0);
});

it('lets both sides send while the task is :dataset', function (TaskStatus $status) {
    $w = chatWorld($status);

    chatService()->post($w['poster'], $w['task'], 'Poster here', null);
    chatService()->post($w['worker'], $w['task'], 'Worker here', null);

    expect(DB::table('chat_messages')->count())->toBe(2);
})->with([TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted]);

it('allows a message 6 days 23 hours after completion', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 6 + 23 / 24);

    chatService()->post($poster, $task, 'Salamat ulit!', null);

    expect(DB::table('chat_messages')->count())->toBe(1)
        ->and(chatService()->lockedAt($task)?->toIso8601ZuluString())->toBe($task->completed_at->copy()->addDays(7)->toIso8601ZuluString());
});

it('locks the chat 7 days after completion with ChatLocked naming locked_at', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 7);
    $lockedAt = $task->completed_at->copy()->addDays(7)->utc()->toIso8601ZuluString();

    expect(fn () => chatService()->post($worker, $task, 'Hello?', null))
        ->toThrow(fn (ChatLocked $e) => expect($e->errors())->toBe(['locked_at' => $lockedAt]));

    expect(DB::table('chat_messages')->count())->toBe(0);
});

it('locks the chat 7 days after a cancellation', function () {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'cancelled', 'cancelled_at' => now()->subDays(8)]);

    expect(fn () => chatService()->post($poster, $task->fresh(), 'Hello?', null))->toThrow(ChatLocked::class);
});

it('follows timers.chat_lock_days', function () {
    W::setSetting('timers', 'chat_lock_days', 2);
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 3);

    expect(fn () => chatService()->post($poster, $task, 'Hello?', null))->toThrow(ChatLocked::class)
        ->and(chatService()->lockedAt($task)?->toIso8601ZuluString())->toBe($task->completed_at->copy()->addDays(2)->toIso8601ZuluString());
});

it('never locks a disputed task and has no lock while the task has not ended', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 30);
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'disputed']);
    $disputed = $task->fresh();
    $running = chatWorld(TaskStatus::InProgress)['task'];

    chatService()->post($poster, $disputed, 'Para sa dispute', null);

    expect(chatService()->lockedAt($disputed))->toBeNull()
        ->and(chatService()->lockedAt($running))->toBeNull()
        ->and(DB::table('chat_messages')->count())->toBe(1);
});

it('writes a system message of the current pairing inside the caller transaction', function () {
    Event::fake([ChatMessageSent::class]);
    $w = chatWorld(TaskStatus::InProgress);

    DB::transaction(fn () => chatService()->system($w['task'], 'Ben started the task.'));

    $row = DB::table('chat_messages')->sole();
    expect($row->type)->toBe('system')
        ->and($row->sender_id)->toBeNull()
        ->and((int) $row->worker_id)->toBe($w['worker']->id)
        ->and($row->body)->toBe('Ben started the task.');
    Event::assertDispatched(ChatMessageSent::class, fn (ChatMessageSent $event) => $event->broadcastWith()['from'] === 'system');
});

it('counts the unread messages from the other side and marks them read up to a message', function () {
    $w = chatWorld();
    $first = W::chat($w['task'], $w['poster'], 'Una');
    $second = W::chat($w['task'], $w['poster'], 'Ikalawa');
    W::chat($w['task'], $w['poster'], 'Ikatlo');
    W::chat($w['task'], $w['worker'], 'Sagot ko');

    expect(chatService()->unreadCount($w['worker'], $w['task']))->toBe(3)
        ->and(chatService()->unreadCount($w['poster'], $w['task']))->toBe(1)
        ->and(chatService()->markRead($w['worker'], $w['task'], $second->ulid))->toBe(1)
        ->and(chatService()->markRead($w['worker'], $w['task'], $first->ulid))->toBe(1)
        ->and(chatService()->markRead($w['worker'], $w['task'], null))->toBe(0)
        ->and(chatService()->unreadCount($w['worker'], $w['task']))->toBe(0);
});

it('masks a 1000-character worst-case body in under 250 ms', function () {
    $w = chatWorld();
    $body = mb_substr(str_repeat('0917 12 at 09:17 2026-10-30 . . 1 2 3 4 5 6 7 8 9 0 @ x . com ', 30), 0, 1000);
    W::chat($w['task'], $w['worker'], mb_substr(str_repeat('9 8 7 6 . . at ', 70), 0, 1000));
    chatService()->post($w['worker'], $w['task'], 'warm up', null);

    $started = hrtime(true);
    chatService()->post($w['worker'], $w['task'], $body, null);
    $ms = (hrtime(true) - $started) / 1e6;

    expect(mb_strlen($body))->toBe(1000)
        ->and($ms)->toBeLessThan(250.0);
});
