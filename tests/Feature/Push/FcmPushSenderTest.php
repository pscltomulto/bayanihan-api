<?php

use App\Models\Device;
use App\Services\Push\FakePushSender;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\PushFixtures as P;

/*
| FCM HTTP v1 without a package (plan task 4, Q17): a service-account JWT
| signed with openssl_sign is exchanged for an access token, cached for
| expires_in - 300 s, and every message is one POST to messages:send.
*/

beforeEach(function () {
    P::configure();
    P::fake();
});

function fcmSender(): PushSender
{
    app()->forgetInstance(PushSender::class);

    return app(PushSender::class);
}

function chatPush(?string $collapseKey = 'chat.01JBF6Q2M8R4T6V8X0Z2B4D6F8'): PushMessage
{
    return new PushMessage(
        title: 'New message',
        body: 'New message about "Car wash sa Piapi"',
        data: ['kind' => 'new_message', 'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'notification_id' => '9b1f3c0e-2a4d-4c55-9a1e-6d1f0c2b3a4e'],
        collapseKey: $collapseKey,
    );
}

it('resolves the fcm driver to the FCM HTTP v1 sender', function () {
    expect(fcmSender())->toBeInstanceOf(FcmPushSender::class);
});

it('posts one message to the project messages:send URL with the bearer access token', function () {
    $device = Device::factory()->create();

    fcmSender()->send($device, chatPush());

    $sends = P::sends();
    expect($sends)->toHaveCount(1)
        ->and($sends[0]->url())->toBe(P::SEND_URL)
        ->and($sends[0]->method())->toBe('POST')
        ->and($sends[0]->header('Authorization'))->toBe(['Bearer '.P::ACCESS_TOKEN]);
});

it('sends the token, the notification, string data and a high priority android block with the collapse key', function () {
    $device = Device::factory()->create();

    fcmSender()->send($device, chatPush());

    $message = P::sends()[0]->data()['message'];
    expect($message['token'])->toBe($device->fcm_token)
        ->and($message['notification'])->toBe(['title' => 'New message', 'body' => 'New message about "Car wash sa Piapi"'])
        ->and($message['data'])->toBe(['kind' => 'new_message', 'task_ulid' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'notification_id' => '9b1f3c0e-2a4d-4c55-9a1e-6d1f0c2b3a4e'])
        ->and($message['android']['priority'])->toBe('high')
        ->and($message['android']['collapse_key'])->toBe('chat.01JBF6Q2M8R4T6V8X0Z2B4D6F8');

    foreach ($message['data'] as $value) {
        expect($value)->toBeString();
    }
});

it('leaves out the collapse key when the message has none', function () {
    fcmSender()->send(Device::factory()->create(), chatPush(null));

    expect(P::sends()[0]->data()['message']['android'])->not->toHaveKey('collapse_key');
});

it('sends every data value as a string even when the caller passed numbers', function () {
    $message = new PushMessage(title: 'Standing lowered', body: 'Your standing is now 90 of 100.', data: ['kind' => 'standing_lowered', 'standing' => 90, 'notification_id' => 'abc'], collapseKey: null);

    fcmSender()->send(Device::factory()->create(), $message);

    expect(P::sends()[0]->data()['message']['data'])->toBe(['kind' => 'standing_lowered', 'standing' => '90', 'notification_id' => 'abc']);
});

it('exchanges an RS256 service-account JWT for the access token with the messaging scope', function () {
    fcmSender()->send(Device::factory()->create(), chatPush());

    $calls = P::tokenCalls();
    expect($calls)->toHaveCount(1);
    $form = $calls[0]->data();
    $jwt = P::jwt((string) $form['assertion']);
    expect($form['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer')
        ->and($jwt['valid'])->toBeTrue()
        ->and($jwt['header']['alg'])->toBe('RS256')
        ->and($jwt['claims']['iss'])->toBe(P::CLIENT_EMAIL)
        ->and($jwt['claims']['scope'])->toBe(P::SCOPE)
        ->and($jwt['claims']['aud'])->toBe(P::TOKEN_URL)
        ->and($jwt['claims']['exp'])->toBeGreaterThan($jwt['claims']['iat']);
});

it('reuses the cached access token for a second send', function () {
    $sender = fcmSender();
    $sender->send(Device::factory()->create(), chatPush());
    $sender->send(Device::factory()->create(), chatPush());

    expect(P::tokenCalls())->toHaveCount(1)
        ->and(P::sends())->toHaveCount(2);
});

it('fetches a new access token once the cached one is within 300 seconds of expiry', function () {
    $sender = fcmSender();
    $sender->send(Device::factory()->create(), chatPush());

    $this->travel(3600 - 300 - 10)->seconds();
    fcmSender()->send(Device::factory()->create(), chatPush());
    expect(P::tokenCalls())->toHaveCount(1);

    $this->travel(20)->seconds();
    fcmSender()->send(Device::factory()->create(), chatPush());
    expect(P::tokenCalls())->toHaveCount(2);
});

it('resolves the fake driver to a sender that records every send and makes no HTTP call', function () {
    config(['bayanihan.push.driver' => 'fake']);
    $sender = fcmSender();
    $device = Device::factory()->create();

    $sender->send($device, chatPush());

    expect($sender)->toBeInstanceOf(FakePushSender::class)
        ->and($sender->sent())->toHaveCount(1)
        ->and($sender->sent()[0]['token'])->toBe($device->fcm_token)
        ->and($sender->sent()[0]['user_id'])->toBe($device->user_id)
        ->and($sender->sent()[0]['message']->title)->toBe('New message');
    Http::assertNothingSent();
});

it('resolves the log driver to a sender that logs the push with only the last 6 characters of the token', function () {
    config(['bayanihan.push.driver' => 'log']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    $device = Device::factory()->create();
    $sender = fcmSender();

    $sender->send($device, chatPush());

    $all = implode("\n", $logged);
    expect($sender)->toBeInstanceOf(LogPushSender::class)
        ->and($logged)->not->toBeEmpty()
        ->and($all)->toContain(substr($device->fcm_token, -6))
        ->and($all)->not->toContain(substr($device->fcm_token, 0, -6));
    Http::assertNothingSent();
});

it('refuses an unknown push driver', function () {
    config(['bayanihan.push.driver' => 'carrier-pigeon']);

    expect(fn () => fcmSender())->toThrow(InvalidArgumentException::class);
});

it('calls both Google endpoints with a 5 second connect timeout and a 10 second timeout', function () {
    $options = [];
    Http::swap(new Factory(app('events')));
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options[parse_url($request->url(), PHP_URL_HOST)] = [$requestOptions['connect_timeout'] ?? null, $requestOptions['timeout'] ?? null];

        return str_starts_with($request->url(), P::TOKEN_URL)
            ? Http::response(['access_token' => P::ACCESS_TOKEN, 'expires_in' => 3600])
            : Http::response(['name' => 'projects/'.P::PROJECT.'/messages/0:1']);
    });

    $result = fcmSender()->send(Device::factory()->create(), chatPush());

    expect($result->status)->toBe(PushResult::SENT)
        ->and($options)->toBe([
            'oauth2.googleapis.com' => [5, 10],
            'fcm.googleapis.com' => [5, 10],
        ]);
});

/**
 * Replace the beforeEach fakes with these send responses.
 *
 * @param  list<mixed>  $sends
 */
function refakeFcm(array $sends): void
{
    Http::swap(new Factory(app('events')));
    P::fake($sends);
}

it('treats a bare 404 without an UNREGISTERED code as a failure, not a gone token', function () {
    refakeFcm([Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.', 'status' => 'NOT_FOUND']], 404)]);

    $result = fcmSender()->send(Device::factory()->create(), chatPush());

    expect($result->status)->toBe(PushResult::FAILED)
        ->and($result->reason)->toContain('404');
});

it('treats a 404 with errorCode UNREGISTERED as a gone token', function () {
    refakeFcm([P::unregistered()]);

    expect(fcmSender()->send(Device::factory()->create(), chatPush())->status)->toBe(PushResult::TOKEN_GONE);
});

it('forgets the cached access token on a 401 and asks for a retry', function () {
    refakeFcm([Http::response(['error' => ['code' => 401, 'message' => 'Request had invalid authentication credentials.', 'status' => 'UNAUTHENTICATED']], 401)]);
    $sender = fcmSender();

    $result = $sender->send(Device::factory()->create(), chatPush());
    $sender->send(Device::factory()->create(), chatPush());

    expect($result->status)->toBe(PushResult::RETRY)
        ->and(P::tokenCalls())->toHaveCount(2)
        ->and(P::sends())->toHaveCount(2);
});
