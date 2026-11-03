<?php

use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7: the private channel task.{ulid} authorises only the poster and
| the current worker, and the auth endpoint refuses closed accounts. The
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

function channelAuth(?User $user, string $ulid): TestResponse
{
    app('auth')->forgetGuards();
    $request = $user === null ? test()->withoutToken() : test()->withToken(AuthFixtures::token($user));

    return $request->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-task.{$ulid}"]);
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

    $response = channelAuth($w[$role], $w['task']->ulid)->assertOk();

    expect((string) $response->json('auth'))->toStartWith('test-key:');
})->with(['poster', 'worker']);

it('refuses a released worker and a stranger with 403 (:dataset)', function (string $role) {
    $w = channelWorld();

    channelAuth($w[$role], $w['task']->ulid)->assertForbidden();
})->with(['released', 'stranger']);

it('refuses an unknown task ulid with 403', function () {
    $w = channelWorld();

    channelAuth($w['poster'], '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertForbidden();
});

it('refuses the channel of a soft-deleted task', function () {
    $w = channelWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['deleted_at' => now()]);

    channelAuth($w['poster'], $w['task']->ulid)->assertForbidden();
});

it('refuses a closed account with the RejectClosedAccount response and deletes its token', function () {
    $w = channelWorld();
    $w['poster']->forceFill(['status' => UserStatus::Closed])->save();

    $response = channelAuth($w['poster'], $w['task']->ulid);

    assertErrorShape($response, 403, 'ACCOUNT_CLOSED');
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $w['poster']->id)->count())->toBe(0);
});

it('refuses a request without a token with 401', function () {
    $w = channelWorld();

    channelAuth(null, $w['task']->ulid)->assertUnauthorized();
});

it('refuses an applicant of an open task', function () {
    $poster = TaskFixtures::poster(0);
    $task = A::task($poster);
    $applicant = A::worker();
    A::application($task, $applicant);

    channelAuth($applicant, $task->ulid)->assertForbidden();
});
