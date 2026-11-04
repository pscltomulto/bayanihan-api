<?php

use App\Models\Device;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Notifications\NewSignIn;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;
use Tests\Support\PushFixtures;

/*
| Fix round 1, A: the new sign-in push is queued after commit, so a slow or
| failing push never holds the users row lock or fails the sign-in.
*/

const SIGN_IN_PHONE = '+639171234567';

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
    $this->user = User::factory()->create(['phone' => SIGN_IN_PHONE]);
    Device::factory()->create(['user_id' => $this->user->id]);
});

function signInAgain(): TestResponse
{
    test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => SIGN_IN_PHONE], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);

    return test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => SIGN_IN_PHONE, 'code' => test()->otp->lastCodeFor(SIGN_IN_PHONE)]);
}

it('queues the new sign-in notification after commit', function () {
    $notice = new NewSignIn('Pixel 8');

    expect($notice)->toBeInstanceOf(ShouldQueue::class)
        ->and($notice->afterCommit)->toBeTrue();

    Queue::fake([SendQueuedNotifications::class]);
    signInAgain()->assertOk();

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job) => $job->notification instanceof NewSignIn);
});

it('signs in and commits the token when the push sender throws', function () {
    Exceptions::fake();
    app()->instance(PushSender::class, new class implements PushSender
    {
        public function send(Device $device, PushMessage $message): PushResult
        {
            throw new RuntimeException('FCM is down');
        }
    });

    signInAgain()->assertOk()->assertJsonPath('data.is_new', false);

    expect(PersonalAccessToken::query()->where('tokenable_id', $this->user->id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $this->user->id)->count())->toBe(1)
        ->and(Device::query()->where('user_id', $this->user->id)->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'FCM is down');
});

it('signs in when the FCM credentials file is missing', function () {
    Exceptions::fake();
    PushFixtures::configure();
    PushFixtures::fake();
    config(['bayanihan.push.fcm.credentials' => storage_path('framework/testing/missing-fcm.json')]);
    app()->forgetInstance(PushSender::class);

    signInAgain()->assertOk();

    expect(PersonalAccessToken::query()->where('tokenable_id', $this->user->id)->count())->toBe(1)
        ->and(PushFixtures::sends())->toBe([]);
    Exceptions::assertReported(RuntimeException::class);
});

it('pushes only once the sign-in transaction has committed', function () {
    $outerLevel = DB::transactionLevel();
    $levels = [];
    app()->instance(PushSender::class, new class($levels) implements PushSender
    {
        /** @param list<int> $levels */
        public function __construct(private array &$levels) {}

        public function send(Device $device, PushMessage $message): PushResult
        {
            $this->levels[] = DB::transactionLevel();

            return PushResult::sent();
        }
    });

    signInAgain()->assertOk();

    expect($levels)->toBe([$outerLevel]);
});

/*
| Fix round 2 (C): the sign-in has committed by the time the notice is queued,
| so a queue outage is reported and never turns the sign-in into a 500.
*/

it('signs in with a token and reports the failure when the queue push throws after commit', function () {
    Exceptions::fake();
    test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => SIGN_IN_PHONE], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    Queue::extend('unreachable', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config): QueueContract
        {
            return new class extends SyncQueue
            {
                public function push($job, $data = '', $queue = null): never
                {
                    throw new RuntimeException('Queue is unreachable');
                }

                public function later($delay, $job, $data = '', $queue = null): never
                {
                    throw new RuntimeException('Queue is unreachable');
                }
            };
        }
    });
    config(['queue.connections.unreachable' => ['driver' => 'unreachable'], 'queue.default' => 'unreachable']);

    $response = test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => SIGN_IN_PHONE, 'code' => test()->otp->lastCodeFor(SIGN_IN_PHONE)]);

    $response->assertOk()->assertJsonPath('data.is_new', false);
    expect($response->json('data.token'))->toBeString()->not->toBeEmpty()
        ->and(PersonalAccessToken::query()->where('tokenable_id', $this->user->id)->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Queue is unreachable');
});
