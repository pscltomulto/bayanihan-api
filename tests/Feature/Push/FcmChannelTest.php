<?php

use App\Enums\NotificationKind;
use App\Models\Device;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\TaskNotice;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PushFixtures as P;

/*
| The channel sends a notification's toPush() to each device of the user
| (at most 5), deletes a device whose token FCM says is gone, throws on a
| retryable failure so the queued channel job retries, and reports anything
| else without touching the device.
*/

beforeEach(fn () => P::configure());

function pushNotice(): TaskNotice
{
    $notice = new TaskNotice(NotificationKind::ProofSubmitted, 'Work reported done', 'Ben says the work is done.', '01JBF6Q2M8R4T6V8X0Z2B4D6F8');
    $notice->id = (string) Str::uuid();

    return $notice;
}

/**
 * @return array{0: User, 1: list<Device>}
 */
function userWithDevices(int $count): array
{
    $user = User::factory()->create();
    $devices = [];

    for ($i = 0; $i < $count; $i++) {
        $devices[] = Device::factory()->create(['user_id' => $user->id, 'fcm_token' => "token-{$i}-".Str::random(40)]);
    }

    return [$user, $devices];
}

function sentTokens(): array
{
    return array_map(fn (Request $request) => $request->data()['message']['token'], P::sends());
}

it('sends the push to every device of the user', function () {
    P::fake();
    [$user, $devices] = userWithDevices(3);

    app(FcmChannel::class)->send($user, pushNotice());

    expect(sentTokens())->toEqualCanonicalizing(array_map(fn (Device $d) => $d->fcm_token, $devices));
});

it('makes no HTTP call for a user without devices', function () {
    P::fake();
    [$user] = userWithDevices(0);

    app(FcmChannel::class)->send($user, pushNotice());

    expect(P::sends())->toBe([])
        ->and(P::tokenCalls())->toBe([]);
});

it('carries the notification id, kind and task in the push data', function () {
    P::fake();
    [$user] = userWithDevices(1);
    $notice = pushNotice();

    app(FcmChannel::class)->send($user, $notice);

    expect(P::sends()[0]->data()['message']['data'])->toBe(['kind' => 'proof_submitted', 'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'notification_id' => $notice->id])
        ->and(P::sends()[0]->data()['message']['notification'])->toBe(['title' => 'Work reported done', 'body' => 'Ben says the work is done.']);
});

it('deletes a device FCM reports as :dataset and still sends to the others', function (Closure $gone) {
    P::fake([$gone()]);
    [$user, $devices] = userWithDevices(3);

    app(FcmChannel::class)->send($user, pushNotice());

    $goneToken = P::sends()[0]->data()['message']['token'];
    expect(P::sends())->toHaveCount(3)
        ->and(Device::query()->where('fcm_token', $goneToken)->exists())->toBeFalse()
        ->and(Device::query()->where('user_id', $user->id)->count())->toBe(2);
})->with([
    'UNREGISTERED' => [fn () => P::unregistered()],
    'an invalid token' => [fn () => P::invalidToken()],
]);

it('throws on a :dataset so the queued channel job retries, and keeps the device', function (int $status) {
    P::fake([P::serverError($status)]);
    [$user] = userWithDevices(1);

    expect(fn () => app(FcmChannel::class)->send($user, pushNotice()))->toThrow(Exception::class)
        ->and(P::sends())->toHaveCount(1)
        ->and(Device::query()->where('user_id', $user->id)->count())->toBe(1);
})->with(['500' => 500, '503' => 503, '429' => 429]);

it('reports a 400 that is not about the token, keeps the device and does not throw', function () {
    Exceptions::fake();
    P::fake([P::badPayload()]);
    [$user] = userWithDevices(2);

    app(FcmChannel::class)->send($user, pushNotice());

    expect(Device::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(P::sends())->toHaveCount(2);
    expect(Exceptions::reported())->not->toBeEmpty();
});

it('touches nothing on the user or the device other than deleting a gone token', function () {
    P::fake();
    [$user, $devices] = userWithDevices(1);
    $before = $devices[0]->fresh()->toArray();

    app(FcmChannel::class)->send($user, pushNotice());

    expect($devices[0]->fresh()->toArray())->toBe($before);
});

it('retries the queued notification 3 times with a 10 then 60 second backoff', function () {
    $notice = pushNotice();

    expect($notice->tries)->toBe(3)
        ->and($notice->backoff())->toBe([10, 60]);
});

it('reports a sender that throws, keeps the device, still sends to the other devices and does not throw', function () {
    Exceptions::fake();
    [$user, $devices] = userWithDevices(2);
    $sender = new class($devices[0]->id) implements PushSender
    {
        /** @var list<int> */
        public array $tried = [];

        public function __construct(private readonly int $failingDeviceId) {}

        public function send(Device $device, PushMessage $message): PushResult
        {
            $this->tried[] = $device->id;

            if ($device->id === $this->failingDeviceId) {
                throw new RuntimeException('Connection reset by peer');
            }

            return PushResult::sent();
        }
    };
    app()->instance(PushSender::class, $sender);

    app(FcmChannel::class)->send($user, pushNotice());

    expect($sender->tried)->toBe([$devices[0]->id, $devices[1]->id])
        ->and(Device::query()->where('user_id', $user->id)->count())->toBe(2);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Connection reset by peer');
});

it('reports a missing credentials file instead of throwing', function () {
    Exceptions::fake();
    P::fake();
    config(['bayanihan.push.fcm.credentials' => storage_path('framework/testing/missing-fcm.json')]);
    app()->forgetInstance(PushSender::class);
    [$user] = userWithDevices(1);

    app(FcmChannel::class)->send($user, pushNotice());

    expect(P::sends())->toBe([])
        ->and(Device::query()->where('user_id', $user->id)->count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('keeps a device on a bare 404 and reports it', function () {
    Exceptions::fake();
    P::fake([Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.', 'status' => 'NOT_FOUND']], 404)]);
    [$user] = userWithDevices(1);

    app(FcmChannel::class)->send($user, pushNotice());

    expect(Device::query()->where('user_id', $user->id)->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'FCM 404'));
});

it('retries only the devices that failed, not the ones already pushed', function () {
    P::fake([Http::response(['name' => 'projects/'.P::PROJECT.'/messages/0:1']), P::serverError(503)]);
    [$user, $devices] = userWithDevices(2);
    $notice = pushNotice();

    expect(fn () => app(FcmChannel::class)->send($user, $notice))->toThrow(RuntimeException::class);
    expect(sentTokens())->toBe([$devices[0]->fcm_token, $devices[1]->fcm_token]);

    app(FcmChannel::class)->send($user, $notice);

    expect(sentTokens())->toBe([$devices[0]->fcm_token, $devices[1]->fcm_token, $devices[1]->fcm_token]);
});

it('pushes every device again for a different notification after a retry', function () {
    P::fake([Http::response(['name' => 'projects/'.P::PROJECT.'/messages/0:1']), P::serverError(503)]);
    [$user, $devices] = userWithDevices(2);

    expect(fn () => app(FcmChannel::class)->send($user, pushNotice()))->toThrow(RuntimeException::class);
    app(FcmChannel::class)->send($user, pushNotice());

    expect(array_slice(sentTokens(), 2))->toBe([$devices[0]->fcm_token, $devices[1]->fcm_token]);
});
