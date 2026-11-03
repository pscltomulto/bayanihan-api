<?php

use App\Enums\NotificationKind;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNotice;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8: read markers (never move back), unread counts and the
| new_message notification: one row per unread burst, a push per message
| collapsed per task, and never the text.
*/

beforeEach(fn () => W::boot('tasks.messages.index', 'tasks.messages.store', 'tasks.messages.read'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function readWorld(): array
{
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker, ['title' => 'Car wash sa Piapi']);

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task];
}

it('counts the messages from the other side as unread and never moves the read marker back', function () {
    $w = readWorld();
    $sent = [];
    foreach (['Una', 'Ikalawa', 'Ikatlo'] as $body) {
        $sent[] = W::say($w['poster'], $w['task'], $body)->assertCreated()->json('data.ulid');
    }
    W::say($w['worker'], $w['task'], 'Sagot ko')->assertCreated();

    expect(W::messages($w['worker'], $w['task'])->json('meta.unread_count'))->toBe(3)
        ->and(W::messages($w['poster'], $w['task'])->json('meta.unread_count'))->toBe(1);

    expect(W::markRead($w['worker'], $w['task'], $sent[1])->assertOk()->json())->toBe(['data' => ['unread_count' => 1]])
        ->and(W::markRead($w['worker'], $w['task'], $sent[0])->assertOk()->json('data.unread_count'))->toBe(1)
        ->and(W::messages($w['worker'], $w['task'])->json('meta.unread_count'))->toBe(1)
        ->and(W::markRead($w['worker'], $w['task'])->assertOk()->json('data.unread_count'))->toBe(0)
        ->and(W::messages($w['worker'], $w['task'])->json('meta.unread_count'))->toBe(0);
});

it('stores the read marker as the id of the last read message for the caller only', function () {
    $w = readWorld();
    $second = null;
    foreach (['Una', 'Ikalawa'] as $body) {
        $second = W::say($w['poster'], $w['task'], $body)->json('data.ulid');
    }

    W::markRead($w['worker'], $w['task'], $second)->assertOk();

    expect((int) DB::table('chat_reads')->where('task_id', $w['task']->id)->where('user_id', $w['worker']->id)->value('last_read_message_id'))
        ->toBe((int) DB::table('chat_messages')->where('ulid', $second)->value('id'))
        ->and(DB::table('chat_reads')->where('user_id', $w['poster']->id)->count())->toBe(0);
});

it('refuses up_to that is not a message of this pairing with 422 (:dataset)', function (string $which) {
    $w = readWorld();
    W::say($w['poster'], $w['task'], 'Una')->assertCreated();
    $otherTask = W::assigned(TaskFixtures::poster(1000), $w['worker']);
    $foreign = match ($which) {
        'another task' => W::chat($otherTask, $w['worker'], 'Iba')->ulid,
        'not a ulid' => 'not-a-ulid',
        'an unknown ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8',
    };

    AuthFixtures::assertValidationError(W::markRead($w['worker'], $w['task'], $foreign), 'up_to');
})->with(['another task', 'not a ulid', 'an unknown ulid']);

it('writes one new_message row for a burst of 3 and pushes each message collapsed per task', function () {
    $w = readWorld();
    W::devices($w['worker'], 1);

    foreach (['Una', 'Ikalawa', 'Ikatlo 0917 000 1234'] as $body) {
        W::say($w['poster'], $w['task'], $body)->assertCreated();
    }

    $rows = A::notices($w['worker'], 'new_message');
    $pushes = W::pushes($w['worker']);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and($rows[0]['data']['body'])->toBe('New message about "Car wash sa Piapi"')
        ->and($pushes)->toHaveCount(3)
        ->and(A::noticeCount($w['poster'], 'new_message'))->toBe(0);

    foreach ($pushes as $push) {
        $text = $push['message']->title.' '.$push['message']->body;
        expect($push['message']->collapseKey)->toBe("chat.{$w['task']->ulid}")
            ->and($push['message']->data['kind'])->toBe('new_message')
            ->and($push['message']->body)->toBe('New message about "Car wash sa Piapi"')
            ->and($text)->not->toContain('Una')->not->toContain('Ikatlo')->not->toContain('number hidden');
    }
});

it('writes a new row for the next message once the recipient has read the burst', function () {
    $w = readWorld();
    W::devices($w['worker'], 1);
    foreach (['Una', 'Ikalawa', 'Ikatlo'] as $body) {
        W::say($w['poster'], $w['task'], $body)->assertCreated();
    }

    W::markRead($w['worker'], $w['task'])->assertOk();
    W::say($w['poster'], $w['task'], 'Ikaapat')->assertCreated();

    expect(A::noticeCount($w['worker'], 'new_message'))->toBe(2)
        ->and(W::pushes($w['worker']))->toHaveCount(4);
});

it('marks the caller unread new_message notifications of this task read, and no others', function () {
    $w = readWorld();
    $other = W::assigned(TaskFixtures::poster(1000), $w['worker']);
    W::say($w['poster'], $w['task'], 'Una')->assertCreated();
    W::say($other->poster, $other, 'Iba')->assertCreated();
    $w['worker']->notify(new TaskNotice(NotificationKind::Accepted, 'Picked', 'You were picked.', $w['task']->ulid));

    W::markRead($w['worker'], $w['task'])->assertOk();

    $unread = DB::table('notifications')->where('notifiable_id', $w['worker']->id)->whereNull('read_at')->get();
    expect($unread->pluck('type')->sort()->values()->all())->toBe(['accepted', 'new_message'])
        ->and(json_decode($unread->firstWhere('type', 'new_message')->data, true)['task_ulid'])->toBe($other->ulid);
});

it('answers a read with no messages with unread_count 0', function () {
    $w = readWorld();

    expect(W::markRead($w['poster'], $w['task'])->assertOk()->json())->toBe(['data' => ['unread_count' => 0]]);
});

it('does not count system messages or the caller own messages as unread', function () {
    $w = readWorld();
    W::chat($w['task'], null, 'Ben started the task.');
    W::say($w['worker'], $w['task'], 'Andito na po')->assertCreated();

    expect(W::messages($w['worker'], $w['task'])->json('meta.unread_count'))->toBe(0);
});
