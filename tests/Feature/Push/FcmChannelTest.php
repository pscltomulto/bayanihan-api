<?php

use App\Enums\NotificationKind;
use App\Models\Device;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\TaskNotice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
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

    expect(fn () => app(FcmChannel::class)->send($user, pushNotice()))->toThrow(Throwable::class)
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
    Exceptions::assertReported(fn (Throwable $e) => true);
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
