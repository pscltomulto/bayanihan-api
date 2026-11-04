<?php

use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Events\ChatMessageSent;
use App\Jobs\AutoReleaseTasks;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7 and fix round 1 (B): the private channel task.{ulid}.{worker ulid}
| is one per pairing. It authorises only the poster and the task's current
| worker, and only for the current worker's pairing; the auth endpoint refuses
| closed accounts. The
| testing broadcaster is null, which authorises nothing, so each test switches
| to a Reverb connection and registers the channels on it.
*/

beforeEach(function () {
    W::boot();
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => '1001',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            'client_options' => [],
        ],
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
});

function channelAuth(?User $user, string $channel): TestResponse
{
    app('auth')->forgetGuards();
    $request = $user === null ? test()->withoutToken() : test()->withToken(AuthFixtures::token($user));

    return $request->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"]);
}

function pairingChannel(Task|string $task, User $worker): string
{
    return 'task.'.($task instanceof Task ? $task->ulid : $task).'.'.$worker->ulid;
}

/**
 * @return array{poster: User, worker: User, released: User, stranger: User, task: Task}
 */
function channelWorld(): array
{
    [$poster, $released] = W::pair();
    $worker = A::worker();
    $task = W::assigned($poster, $worker);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $released->id]);

    return ['poster' => $poster, 'worker' => $worker, 'released' => $released, 'stranger' => A::worker(), 'task' => $task];
}

it('authorises the poster and the current worker with a signed auth string (:dataset)', function (string $role) {
    $w = channelWorld();

    $response = channelAuth($w[$role], pairingChannel($w['task'], $w['worker']))->assertOk();

    expect((string) $response->json('auth'))->toStartWith('test-key:');
})->with(['poster', 'worker']);

it('refuses a released worker and a stranger with 403 on the current pairing (:dataset)', function (string $role) {
    $w = channelWorld();

    channelAuth($w[$role], pairingChannel($w['task'], $w['worker']))->assertForbidden();
})->with(['released', 'stranger']);

it('refuses everyone, the poster included, on a pairing that is not the current one (:dataset)', function (string $role, string $pairing) {
    $w = channelWorld();

    channelAuth($w[$role], pairingChannel($w['task'], $w[$pairing]))->assertForbidden();
})->with([
    'poster on the released pairing' => ['poster', 'released'],
    'released worker on its own old pairing' => ['released', 'released'],
    'current worker on the released pairing' => ['worker', 'released'],
    'poster on a stranger pairing' => ['poster', 'stranger'],
    'stranger on its own pairing' => ['stranger', 'stranger'],
]);

it('refuses the old task channel without a worker ulid', function () {
    $w = channelWorld();

    channelAuth($w['poster'], "task.{$w['task']->ulid}")->assertForbidden();
});

it('refuses an unknown task ulid with 403', function () {
    $w = channelWorld();

    channelAuth($w['poster'], pairingChannel('01JBF6Q2M8R4T6V8X0Z2B4D6F8', $w['worker']))->assertForbidden();
});

it('moves the chat to the new pairing once the worker is replaced', function () {
    Event::fake([ChatMessageSent::class]);
    [$poster, $first] = W::pair();
    $second = A::worker();
    $stranger = A::worker();
    $task = W::assigned($poster, $first);

    channelAuth($first, pairingChannel($task, $first))->assertOk();

    DB::table('tasks')->where('id', $task->id)->update(['worker_id' => $second->id]);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $first->id]);
    W::say($second, $task, 'Ako na po ang bagong worker.')->assertCreated();

    $channels = Event::dispatched(ChatMessageSent::class)->map(fn (array $args) => $args[0]->broadcastOn()[0]->name)->all();

    expect($channels)->toBe(['private-'.pairingChannel($task, $second)])
        ->and($channels)->not->toContain('private-'.pairingChannel($task, $first));
    channelAuth($first, pairingChannel($task, $second))->assertForbidden();
    channelAuth($first, pairingChannel($task, $first))->assertForbidden();
    channelAuth($poster, pairingChannel($task, $second))->assertOk();
    channelAuth($second, pairingChannel($task, $second))->assertOk();
    channelAuth($stranger, pairingChannel($task, $second))->assertForbidden();
});

it('gives the channel name to the poster and the current worker only', function () {
    $w = channelWorld();
    $expected = pairingChannel($w['task'], $w['worker']);

    foreach (['poster', 'worker'] as $role) {
        app('auth')->forgetGuards();
        $data = test()->withToken(AuthFixtures::token($w[$role]))->getJson("/api/v1/tasks/{$w['task']->ulid}")->assertOk()->json('data');

        expect($data['chat_channel'])->toBe($expected, "chat_channel for {$role}");
    }

    foreach (['released', 'stranger'] as $role) {
        app('auth')->forgetGuards();
        $content = (string) test()->withToken(AuthFixtures::token($w[$role]))->getJson("/api/v1/tasks/{$w['task']->ulid}")->assertNotFound()->getContent();

        expect($content)->not->toContain($expected);
    }
});

it('gives no channel name while the task has no worker', function () {
    $poster = TaskFixtures::poster(0);
    $task = A::task($poster);

    app('auth')->forgetGuards();
    $data = test()->withToken(AuthFixtures::token($poster))->getJson("/api/v1/tasks/{$task->ulid}")->assertOk()->json('data');

    expect($data)->toHaveKey('chat_channel')
        ->and($data['chat_channel'])->toBeNull();
});

it('refuses the channel of a soft-deleted task', function () {
    $w = channelWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['deleted_at' => now()]);

    channelAuth($w['poster'], pairingChannel($w['task'], $w['worker']))->assertForbidden();
});

it('refuses a closed account with the RejectClosedAccount response and deletes its token', function () {
    $w = channelWorld();
    $w['poster']->forceFill(['status' => UserStatus::Closed])->save();

    $response = channelAuth($w['poster'], pairingChannel($w['task'], $w['worker']));

    assertErrorShape($response, 403, 'ACCOUNT_CLOSED');
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $w['poster']->id)->count())->toBe(0);
});

it('refuses a request without a token with 401', function () {
    $w = channelWorld();

    channelAuth(null, pairingChannel($w['task'], $w['worker']))->assertUnauthorized();
});

it('refuses an applicant of an open task', function () {
    $poster = TaskFixtures::poster(0);
    $task = A::task($poster);
    $applicant = A::worker();
    A::application($task, $applicant);

    channelAuth($applicant, pairingChannel($task, $applicant))->assertForbidden();
});

/*
| Fix round 2 (A): a worker soft-deleted while assigned still names the pairing.
*/

it('posts the poster message and broadcasts it on the pairing of a soft-deleted worker', function () {
    Event::fake([ChatMessageSent::class]);
    $w = channelWorld();
    DB::table('users')->where('id', $w['worker']->id)->update(['deleted_at' => now()]);

    W::say($w['poster'], $w['task'], 'Nandiyan pa po ba kayo?')->assertCreated();

    $channels = Event::dispatched(ChatMessageSent::class)->map(fn (array $args) => $args[0]->broadcastOn()[0]->name)->all();
    expect($channels)->toBe(['private-'.pairingChannel($w['task'], $w['worker'])]);
});

it('sends the auto-release system message on the pairing of a soft-deleted worker', function () {
    Event::fake([ChatMessageSent::class]);
    Exceptions::fake();
    [$poster, $worker] = W::pair();
    $task = W::due($poster, $worker);
    DB::table('users')->where('id', $worker->id)->update(['deleted_at' => now()]);

    app()->call([new AutoReleaseTasks, 'handle']);

    Exceptions::assertNothingReported();
    expect($task->fresh()->status)->toBe(TaskStatus::Completed)
        ->and(DB::table('chat_messages')->where('task_id', $task->id)->whereNull('sender_id')->count())->toBeGreaterThan(0);
    $channels = Event::dispatched(ChatMessageSent::class)->map(fn (array $args) => $args[0]->broadcastOn()[0]->name)->unique()->values()->all();
    expect($channels)->toBe(['private-'.pairingChannel($task, $worker)]);
});

it('still authorises the poster and refuses the soft-deleted worker on its pairing', function () {
    $w = channelWorld();
    DB::table('users')->where('id', $w['worker']->id)->update(['deleted_at' => now()]);

    channelAuth($w['poster'], pairingChannel($w['task'], $w['worker']))->assertOk();
    channelAuth($w['worker'], pairingChannel($w['task'], $w['worker']))->assertUnauthorized();
});

it('gives the poster the chat channel of a soft-deleted worker', function () {
    $w = channelWorld();
    DB::table('users')->where('id', $w['worker']->id)->update(['deleted_at' => now()]);

    app('auth')->forgetGuards();
    $data = test()->withToken(AuthFixtures::token($w['poster']))->getJson("/api/v1/tasks/{$w['task']->ulid}")->assertOk()->json('data');

    expect($data['chat_channel'])->toBe(pairingChannel($w['task'], $w['worker']));
});
