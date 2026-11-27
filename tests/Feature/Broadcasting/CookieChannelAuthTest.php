<?php

use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Testing\TestResponse;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Laravel\Reverb\Protocols\Pusher\Server;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;
use Tests\Support\WorkFixtures as W;

/*
| Run I1 task 5: the PWA authorises the private chat channel
| task.{ulid}.{worker_ulid} with its session cookie and X-CSRF-TOKEN, under
| the same rules as a token client (TaskChannelTest), and Reverb accepts
| sockets only from the frontend hosts.
*/

beforeEach(function () {
    W::boot();
    Browser::useDatabaseSessions();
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

function cookieChannelAuth(Browser $browser, string $channel): TestResponse
{
    return $browser->json('POST', '/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"]);
}

function cookieChannel(Task $task, User $worker): string
{
    return 'task.'.$task->ulid.'.'.$worker->ulid;
}

/**
 * @return array{poster: User, worker: User, stranger: User, task: Task}
 */
function cookieChannelWorld(): array
{
    [$poster] = W::pair();
    $worker = A::worker();

    return ['poster' => $poster, 'worker' => $worker, 'stranger' => A::worker(), 'task' => W::assigned($poster, $worker)];
}

function channelBrowser(User $user): Browser
{
    $browser = new Browser;
    $browser->signIn($user)->assertOk();
    expect($browser->sessionId())->not->toBeNull('the sign-in started no app session');

    return $browser;
}

it('authorises the poster and the worker by cookie with a signed auth string (:dataset)', function (string $role) {
    $w = cookieChannelWorld();

    $response = cookieChannelAuth(channelBrowser($w[$role]), cookieChannel($w['task'], $w['worker']))->assertOk();

    expect((string) $response->json('auth'))->toStartWith('test-key:');
})->with(['poster', 'worker']);

it('refuses a stranger by cookie with 403', function () {
    $w = cookieChannelWorld();

    cookieChannelAuth(channelBrowser($w['stranger']), cookieChannel($w['task'], $w['worker']))->assertForbidden();
});

it('refuses the poster by cookie on a pairing with the wrong worker ulid', function () {
    $w = cookieChannelWorld();

    cookieChannelAuth(channelBrowser($w['poster']), cookieChannel($w['task'], $w['stranger']))->assertForbidden();
});

it('refuses a cookie channel auth without X-CSRF-TOKEN with 419', function () {
    $w = cookieChannelWorld();
    $browser = channelBrowser($w['poster']);

    assertErrorShape(cookieChannelAuth($browser->withoutCsrfToken(), cookieChannel($w['task'], $w['worker'])), 419, 'PAGE_EXPIRED');
});

it('refuses a cookie channel auth after the user signed out everywhere with 401', function () {
    $w = cookieChannelWorld();
    $browser = channelBrowser($w['poster']);
    cookieChannelAuth($browser, cookieChannel($w['task'], $w['worker']))->assertOk();
    app('auth')->forgetGuards();
    test()->withToken(AuthFixtures::token($w['poster']))->postJson('/api/v1/auth/tokens/revoke-all')->assertNoContent();

    assertErrorShape(cookieChannelAuth($browser, cookieChannel($w['task'], $w['worker'])), 401, 'UNAUTHENTICATED');
});

it('refuses a cookie channel auth for a closed account with 403 ACCOUNT_CLOSED', function () {
    $w = cookieChannelWorld();
    $browser = channelBrowser($w['poster']);
    $w['poster']->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape(cookieChannelAuth($browser, cookieChannel($w['task'], $w['worker'])), 403, 'ACCOUNT_CLOSED');
});

it('applies broadcast-auth, 60 a minute, to a cookie client', function () {
    $w = cookieChannelWorld();
    $browser = channelBrowser($w['poster']);
    $channel = cookieChannel($w['task'], $w['worker']);

    foreach (range(1, 60) as $i) {
        cookieChannelAuth($browser, $channel)->assertOk();
    }

    AuthFixtures::assertThrottled(cookieChannelAuth($browser, $channel));
});

it('still authorises a token client without Origin', function () {
    $w = cookieChannelWorld();
    app('auth')->forgetGuards();

    test()->withToken(AuthFixtures::token($w['poster']))
        ->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-'.cookieChannel($w['task'], $w['worker'])])
        ->assertOk();
});

// --- Reverb origin check -----------------------------------------------------------------------

function reverbAcceptsOrigin(string $origin): bool
{
    $application = app(ApplicationProvider::class)->all()->first();
    expect($application)->toBeInstanceOf(Application::class);

    // Mockery cannot build Connection (its control() default is an int for a string),
    // so a bare subclass carries the app and the handshake's Origin.
    $connection = new class($application, $origin) extends Connection
    {
        public function __construct(Application $application, ?string $origin)
        {
            $this->application = $application;
            $this->origin = $origin;
        }

        public function identifier(): string
        {
            return 'test';
        }

        public function id(): string
        {
            return 'test';
        }

        public function send(string $message): void {}

        public function control(string $type = 'ping'): void {}

        public function terminate(): void {}
    };

    try {
        // verifyOrigin() reads only the connection; the socket server's dependencies exist only under reverb:start.
        $server = (new ReflectionClass(Server::class))->newInstanceWithoutConstructor();
        (new ReflectionMethod(Server::class, 'verifyOrigin'))->invoke($server, $connection);

        return true;
    } catch (InvalidOrigin) {
        return false;
    }
}

it('lets Reverb accept a socket from the app origin', function () {
    expect(reverbAcceptsOrigin(Browser::APP_ORIGIN))->toBeTrue();
});

it('makes Reverb refuse a socket from another origin (:dataset)', function (string $origin) {
    expect(reverbAcceptsOrigin($origin))->toBeFalse();
})->with([
    'another site' => ['https://evil.example'],
    'a look-alike subdomain' => ['http://app.bayanihan.test.evil.example'],
]);
