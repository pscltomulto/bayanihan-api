<?php

use App\Exceptions\Domain\InvalidTransition;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Observability\Scrubber;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\SentrySdk;
use Sentry\Stacktrace;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 6 (Q7): Sentry for errors only, scrubbed.
|
| Contract:
|   config/sentry.php  dsn SENTRY_LARAVEL_DSN (empty: nothing is sent), send_default_pii
|     false, traces_sample_rate 0 by default, breadcrumbs.sql_bindings false,
|     max_request_body_size 'never', environment APP_ENV, release SENTRY_RELEASE, and
|     before_send / before_send_transaction / before_breadcrumb as static callables
|     [Scrubber::class, 'beforeSend' | 'beforeSendTransaction' | 'beforeBreadcrumb']
|     (no closures, so config:cache works).
|   bootstrap/app.php  Integration::handles($exceptions): reported exceptions reach Sentry;
|     DomainException, validation, auth, 404 and throttle exceptions are not reported.
|   After auth, a middleware sets the Sentry user to {id: ulid} for an app user and
|     {id: "staff:{id}"} with metadata role for staff — never a phone, email, name or IP.
| These tests swap a recording transport in through the `transport` option, so nothing
| leaves the process. Sentry classes are named as strings until the SDK is installed.
*/

beforeEach(function () {
    R::boot();
    expect(class_exists('Sentry\Laravel\ServiceProvider'))->toBeTrue('sentry/sentry-laravel is not installed');
});

/**
 * A fresh hub built from config with a transport that records every event.
 */
function sentryRecorder(): object
{
    $recorder = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };

    config(['sentry.dsn' => 'https://publickey@sentry.example.test/1', 'sentry.transport' => $recorder]);
    app()->forgetInstance('sentry');
    app()->forgetInstance(HubInterface::class);
    SentrySdk::setCurrentHub(app('sentry'));

    return $recorder;
}

function sentryEventJson(Event $event): string
{
    return (string) json_encode([
        'message' => $event->getMessage(),
        'exceptions' => array_map(fn ($e) => $e->getValue(), $event->getExceptions()),
        'request' => $event->getRequest(),
        'extra' => $event->getExtra(),
        'tags' => $event->getTags(),
        'contexts' => $event->getContexts(),
        'breadcrumbs' => array_map(fn ($b) => [$b->getMessage(), $b->getMetadata()], $event->getBreadcrumbs()),
        'user' => $event->getUser() === null ? null : [$event->getUser()->getId(), $event->getUser()->getEmail(), $event->getUser()->getUsername(), $event->getUser()->getIpAddress(), $event->getUser()->getMetadata()],
    ]);
}

it('configures Sentry for errors only, without default PII, bindings or request bodies', function () {
    expect(config('sentry.send_default_pii'))->toBeFalse()
        ->and((float) config('sentry.traces_sample_rate'))->toBe(0.0)
        ->and(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse()
        ->and(config('sentry.max_request_body_size'))->toBe('never')
        ->and(config('sentry.environment'))->toBe(config('app.env'))
        ->and(config('sentry.dsn'))->toBeEmpty();
});

it('collects no stack frame variables, query data, queue arguments, request bodies or user info', function () {
    expect(config('sentry.data_collection.stack_frame_variables'))->toBeFalse()
        ->and(config('sentry.data_collection.database_query_data'))->toBeFalse()
        ->and(config('sentry.data_collection.queues'))->toBeFalse()
        ->and(config('sentry.data_collection.http_bodies'))->toBe([])
        ->and(config('sentry.data_collection.user_info'))->toBeFalse()
        ->and(config('sentry.data_collection.cookies'))->toBe(['mode' => 'off'])
        ->and(config('sentry.data_collection.gen_ai'))->toBe(['inputs' => false, 'outputs' => false]);
});

it('sends no frame variables for an exception thrown inside a method taking a phone', function () {
    $recorder = sentryRecorder();
    $sender = new class
    {
        public function send(string $phone, string $code): void
        {
            throw new RuntimeException('SMS gateway refused the message');
        }
    };

    try {
        $sender->send('+639171234567', '482913');
    } catch (RuntimeException $e) {
        report($e);
    }

    expect($recorder->events)->toHaveCount(1);
    $frames = collect($recorder->events[0]->getExceptions())->flatMap(fn (ExceptionDataBag $bag) => $bag->getStacktrace()?->getFrames() ?? []);
    expect($frames)->not->toBeEmpty()
        ->and($frames->filter(fn (Frame $frame) => $frame->getVars() !== [])->all())->toBe([])
        ->and((string) json_encode($frames->map(fn (Frame $frame) => [$frame->getFunctionName(), $frame->getVars()])))->not->toContain('9171234567')->not->toContain('482913');
});

it('clears the variables of every exception and event stack frame in beforeSend', function () {
    $frame = fn () => new Frame('send', 'app/Services/OtpService.php', 61, null, null, ['phone' => '+639171234567', 'code' => '482913']);
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('failed'), new Stacktrace([$frame(), $frame()]))]);
    $event->setStacktrace(new Stacktrace([$frame()]));

    $scrubbed = Scrubber::beforeSend($event, null);

    $frames = [...$scrubbed->getExceptions()[0]->getStacktrace()->getFrames(), ...$scrubbed->getStacktrace()->getFrames()];
    expect($frames)->toHaveCount(3)
        ->and(array_map(fn (Frame $frame) => $frame->getVars(), $frames))->toBe([[], [], []]);
});

it('marks the OTP phone and code parameters sensitive so traces hide them', function (string $method, string $parameter) {
    $found = collect((new ReflectionMethod(OtpService::class, $method))->getParameters())->firstWhere('name', $parameter);

    expect($found)->not->toBeNull()
        ->and($found->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    ['request', 'phone'],
    ['verify', 'phone'],
    ['verify', 'code'],
    ['maySignIn', 'phone'],
]);

it('points the before-send hooks at the Scrubber as static callables', function () {
    expect(config('sentry.before_send'))->toBe([Scrubber::class, 'beforeSend'])
        ->and(config('sentry.before_send_transaction'))->toBe([Scrubber::class, 'beforeSendTransaction'])
        ->and(config('sentry.before_breadcrumb'))->toBe([Scrubber::class, 'beforeBreadcrumb']);
});

it('sends exactly one scrubbed event for a reported exception', function () {
    $recorder = sentryRecorder();

    report(new RuntimeException('Payout to 09171234567 failed for Bearer 12|AbCdEfGh123'));

    expect($recorder->events)->toHaveCount(1);
    expect(sentryEventJson($recorder->events[0]))->not->toContain('9171234567')->not->toContain('AbCdEfGh123');
});

it('sends a duplicate-phone QueryException with the SQL and without the phone', function () {
    $recorder = sentryRecorder();
    User::factory()->create(['phone' => '+639171234567']);

    try {
        User::factory()->create(['phone' => '+639171234567']);
        $this->fail('The duplicate phone was not refused');
    } catch (QueryException $e) {
        report($e);
    }

    expect($recorder->events)->toHaveCount(1);
    $json = sentryEventJson($recorder->events[0]);
    expect($json)->toContain('insert into')->not->toContain('9171234567');
});

it('keeps SQL bindings out of breadcrumbs', function () {
    $recorder = sentryRecorder();
    DB::table('users')->where('phone', '+639171234567')->where('legal_name', 'Rosa Maria Dumaguete')->first();

    report(new RuntimeException('after a query'));

    expect($recorder->events)->toHaveCount(1);
    expect(sentryEventJson($recorder->events[0]))->not->toContain('9171234567')->not->toContain('Rosa Maria');
});

it('does not report :dataset', function (Closure $exception) {
    $recorder = sentryRecorder();

    report($exception());

    expect($recorder->events)->toBe([]);
})->with([
    'a domain exception (409)' => [fn () => (new ReflectionClass(InvalidTransition::class))->newInstanceWithoutConstructor()],
    'a validation error' => [fn () => ValidationException::withMessages(['phone' => 'Invalid.'])],
    'an authentication error' => [fn () => new AuthenticationException],
    'a missing model' => [fn () => new ModelNotFoundException],
    'a 404' => [fn () => new NotFoundHttpException],
    'a throttled request' => [fn () => new ThrottleRequestsException],
]);

it('sends nothing and throws nothing without a DSN', function () {
    config(['sentry.dsn' => null]);
    app()->forgetInstance('sentry');
    app()->forgetInstance(HubInterface::class);
    SentrySdk::setCurrentHub(app('sentry'));

    report(new RuntimeException('no dsn'));

    expect(SentrySdk::getCurrentHub()->getClient()?->getOptions()->getDsn())->toBeNull();
});

it('identifies an app user by ulid only', function () {
    $recorder = sentryRecorder();
    $user = User::factory()->tier2()->create(['phone' => '+639171234567', 'display_name' => 'Rosa Dumaguete']);
    $token = $user->createToken('Rosa phone')->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    \Sentry\captureMessage('probe');

    $sent = $recorder->events[array_key_last($recorder->events)];
    expect($sent->getUser()?->getId())->toBe($user->ulid)
        ->and($sent->getUser()?->getEmail())->toBeNull()
        ->and($sent->getUser()?->getUsername())->toBeNull()
        ->and($sent->getUser()?->getIpAddress())->toBeNull()
        ->and(sentryEventJson($sent))->not->toContain('9171234567')->not->toContain('Rosa');
});

it('identifies a staff member as staff:{id} with the role only', function () {
    $recorder = sentryRecorder();
    $staff = AF::staff('admin', attributes: ['name' => 'Lito Ramos', 'email' => 'lito@bayanihan.test']);

    AF::get($staff, '/admin')->assertOk();
    \Sentry\captureMessage('probe');

    $sent = $recorder->events[array_key_last($recorder->events)];
    expect($sent->getUser()?->getId())->toBe("staff:{$staff->id}")
        ->and($sent->getUser()?->getMetadata()['role'] ?? null)->toBe('admin')
        ->and($sent->getUser()?->getEmail())->toBeNull()
        ->and($sent->getUser()?->getIpAddress())->toBeNull()
        ->and(sentryEventJson($sent))->not->toContain('lito@bayanihan.test')->not->toContain('Lito Ramos');
});

// --- the Scrubber's Sentry hooks -------------------------------------------------------

it('strips the request body and cookies and scrubs headers, query, extra, tags and contexts in beforeSend', function () {
    $event = Event::createEvent();
    $event->setMessage('OTP for 09171234567 sent');
    $event->setRequest([
        'url' => 'https://api.bayanihan.test/api/v1/auth/otp/verify?phone=09171234567&page=2',
        'method' => 'POST',
        'query_string' => 'phone=09171234567&page=2',
        'data' => ['phone' => '09171234567', 'code' => '123456'],
        'cookies' => ['bayanihan_session' => 'abc'],
        'headers' => ['Authorization' => ['Bearer 12|AbCdEfGh123'], 'Accept' => ['application/json']],
    ]);
    $event->setExtra(['payload' => ['account_number' => '09181234567'], 'points' => 500]);
    $event->setTags(['phone' => '09171234567', 'queue' => 'default']);
    $event->setContext('task', ['exact_location' => '9.3068,123.3054', 'ulid' => '01jd5x8k2m3n4p5q6r7s8t9v0w']);
    $event->setUser(UserDataBag::createFromArray(['id' => 'u1', 'email' => 'rosa@example.test', 'ip_address' => '203.0.113.9']));

    $scrubbed = Scrubber::beforeSend($event, null);

    expect($scrubbed)->not->toBeNull();
    $request = $scrubbed->getRequest();
    $json = sentryEventJson($scrubbed);
    expect($request)->not->toHaveKey('data')->not->toHaveKey('cookies')
        ->and($json)->not->toContain('9171234567')->not->toContain('9181234567')->not->toContain('AbCdEfGh123')
        ->not->toContain('123456')->not->toContain('123.3054')->not->toContain('rosa@example.test')->not->toContain('203.0.113.9')
        ->and($request['query_string'])->toContain('page=2')
        ->and($scrubbed->getExtra()['points'])->toBe(500)
        ->and($scrubbed->getTags()['queue'])->toBe('default');
});

it('scrubs exception values in beforeSend, using the QueryException from the hint', function () {
    $exception = new QueryException('mysql', 'insert into `users` (`phone`) values (?)', ['+639171234567'], new PDOException("Duplicate entry '+639171234567' for key 'users.users_phone_unique'"));
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag($exception)]);

    $scrubbed = Scrubber::beforeSend($event, EventHint::fromArray(['exception' => $exception]));

    expect($scrubbed->getExceptions()[0]->getValue())->toContain('insert into `users` (`phone`) values (?)')->not->toContain('9171234567');
});

it('drops bindings and scrubs urls in beforeBreadcrumb', function () {
    $sql = Scrubber::beforeBreadcrumb(new Breadcrumb('info', 'default', 'db.sql.query', 'select * from `users` where `phone` = ?', ['bindings' => ['+639171234567'], 'connectionName' => 'mysql']));
    $http = Scrubber::beforeBreadcrumb(new Breadcrumb('info', 'http', 'http', null, ['url' => 'https://fcm.example.test/send?token=fcm-secret-token&x=1']));

    expect($sql?->getMessage())->toBe('select * from `users` where `phone` = ?')
        ->and((string) json_encode($sql?->getMetadata()))->not->toContain('9171234567')
        ->and((string) json_encode($http?->getMetadata()))->not->toContain('fcm-secret-token')->toContain('x=1');
});

it('scrubs a transaction the same way in beforeSendTransaction', function () {
    $event = Event::createTransaction();
    $event->setRequest(['url' => 'https://api.bayanihan.test/api/v1/users?phone=09171234567', 'data' => ['legal_name' => 'Rosa Maria']]);

    $scrubbed = Scrubber::beforeSendTransaction($event, null);

    expect(sentryEventJson($scrubbed))->not->toContain('9171234567')->not->toContain('Rosa Maria');
});
