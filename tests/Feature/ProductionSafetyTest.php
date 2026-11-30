<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Services\Push\FcmPushSender;
use App\Services\Push\PushSender;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;
use Tests\Support\PushFixtures;

it('refuses to boot in production with APP_DEBUG on', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => true]);

    (new AppServiceProvider($this->app))->boot();
})->throws(RuntimeException::class, 'APP_DEBUG must be false in production.');

it('boots in production with APP_DEBUG off', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
});

it('refuses the :dataset push driver in production', function (string $driver) {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.push.driver' => $driver]);
    $this->app->forgetInstance(PushSender::class);

    expect(function () {
        (new AppServiceProvider($this->app))->boot();
        $this->app->make(PushSender::class);
    })->toThrow(RuntimeException::class);
})->with(['log', 'fake']);

it('refuses to boot in production with the :dataset push driver, before anything resolves the sender', function (string $driver) {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.push.driver' => $driver]);
    $this->app->forgetInstance(PushSender::class);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'PUSH_DRIVER must be fcm in production.');
})->with(['log', 'fake', 'carrier-pigeon']);

it('refuses to boot in production when the FCM credentials file is :dataset', function (Closure $credentials) {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.push.fcm.credentials' => $credentials()]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'FCM_CREDENTIALS must be a readable file in production.');
})->with([
    'missing' => [fn () => storage_path('framework/testing/missing-fcm.json')],
    'not set' => [fn () => null],
    'a directory' => [fn () => storage_path('framework/testing')],
]);

it('boots outside production with the log push driver and no credentials', function () {
    config(['app.debug' => false, 'bayanihan.push.driver' => 'log', 'bayanihan.push.fcm.credentials' => null]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
});

it('allows the fcm push driver in production', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);

    (new AppServiceProvider($this->app))->boot();

    expect($this->app->make(PushSender::class))->toBeInstanceOf(FcmPushSender::class);
});

it('refuses to boot in production without trusted proxies', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => []]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'TRUSTED_PROXIES must be set in production.');
});

it('refuses to boot in production when TRUSTED_PROXIES trusts every address (:dataset)', function (array $proxies) {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => $proxies]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'TRUSTED_PROXIES must list the proxy addresses in production, not a wildcard.');
})->with([
    'star' => [['*']],
    'double star' => [['**']],
    'star after a range' => [['10.0.0.0/8', '*']],
    'every IPv4 address' => [['0.0.0.0/0']],
    'every IPv6 address' => [['::/0']],
    'every IPv4 address after a range' => [['10.0.0.0/8', '0.0.0.0/0']],
]);

it('refuses to boot in production when APP_URL is :dataset', function (?string $url) {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'app.url' => $url]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'APP_URL must be an absolute URL with a host in production.');
})->with([
    'empty' => [''],
    'not set' => [null],
    'a bare path' => ['/bayanihan'],
    'without a host' => ['https://'],
]);

it('boots outside production without trusted proxies', function () {
    config(['app.debug' => false, 'bayanihan.push.driver' => 'log', 'bayanihan.trusted_proxies' => []]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
});

it('refuses to boot the console in production unless the session cookie is secure-only (:dataset)', function (mixed $secure) {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'session.secure' => $secure]);

    expect(fn () => (new FortifyServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'SESSION_SECURE_COOKIE must be true in production.');
})->with(['not set' => [null], 'false' => [false]]);

it('boots the console in production with a secure-only session cookie, and outside production without one', function () {
    config(['session.secure' => null]);
    expect(fn () => (new FortifyServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);

    $this->app['env'] = 'production';
    config(['app.debug' => false, 'session.secure' => true]);
    expect(fn () => (new FortifyServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
});

it('documents SESSION_SECURE_COOKIE in .env.example', function () {
    expect((string) file_get_contents(base_path('.env.example')))->toMatch('/^SESSION_SECURE_COOKIE=/m');
});

/*
| Phase 9 (plan task 2, Q3): the fake payment gateway never runs in production.
*/

it('refuses to boot in production with payments live on the fake driver', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'bayanihan.payments_live' => true, 'bayanihan.payments.driver' => 'fake']);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->toThrow(LogicException::class);
});

it('boots in production with payments not live on the fake driver', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'bayanihan.payments_live' => false, 'bayanihan.payments.driver' => 'fake', 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(LogicException::class);
});

it('boots on staging with payments live on the fake driver', function () {
    $this->app['env'] = 'staging';
    config(['app.debug' => false, 'bayanihan.payments_live' => true, 'bayanihan.payments.driver' => 'fake']);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(LogicException::class);
});

/**
 * Route names of a fresh process booted with APP_ENV=$env (production needs its boot checks satisfied).
 *
 * @return list<string>
 */
function routeNamesBootedIn(string $env): array
{
    PushFixtures::configure();
    $process = new Process([PHP_BINARY, base_path('artisan'), 'route:list', '--json'], base_path(), [
        'APP_ENV' => $env,
        'APP_DEBUG' => 'false',
        'APP_URL' => 'https://api.bayanihan.example',
        'PUSH_DRIVER' => 'fcm',
        'FCM_PROJECT_ID' => PushFixtures::PROJECT,
        'FCM_CREDENTIALS' => (string) config('bayanihan.push.fcm.credentials'),
        'TRUSTED_PROXIES' => '10.0.0.0/8',
        'FRONTEND_URLS' => 'https://app.bayanihan.example',
        'SESSION_DRIVER' => 'redis',
        'APP_SESSION_COOKIE' => '__Host-bayanihan_app_session',
        'SESSION_SECURE_COOKIE' => 'true',
        'PAYMENTS_LIVE' => 'false',
        'PAYMENTS_DRIVER' => 'fake',
        'FAKE_GATEWAY_WEBHOOK_SECRET' => 'whsec_route_list',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
    ], null, 120);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());

    return array_values(array_filter(array_column(json_decode($process->getOutput(), true), 'name')));
}

it('registers the fake checkout routes on staging', function () {
    expect(routeNamesBootedIn('staging'))->toContain('fake-gateway.checkout.show', 'fake-gateway.checkout.submit');
});

it('registers no fake checkout route in production', function () {
    $names = routeNamesBootedIn('production');

    expect($names)->toContain('api.v1.webhooks.store')
        ->and(array_filter($names, fn (string $name) => str_starts_with($name, 'fake-gateway.')))->toBe([]);
});

/*
| Phase 10 plan task 4 (Q4): production refuses to boot with backups enabled
| (a backup bucket set) and no archive password, so a backup is never written
| unencrypted. The check reads config('backup.backup.password').
*/

it('refuses to boot in production with backups enabled and :dataset archive password', function (?string $password) {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'bayanihan.ops.backups.enabled' => true, 'backup.backup.password' => $password]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())
        ->toThrow(RuntimeException::class, 'BACKUP_ARCHIVE_PASSWORD must be set in production when backups are enabled.');
})->with(['an empty' => [''], 'no' => [null]]);

it('boots in production with backups enabled and an archive password, or with backups disabled', function (bool $enabled, ?string $password) {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'bayanihan.ops.backups.enabled' => $enabled, 'backup.backup.password' => $password, 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
})->with([
    'enabled with a password' => [true, 'a-long-archive-password'],
    'disabled without a password' => [false, null],
]);

/*
| Phase 10 plan task 6 (Q7): production boots without a Sentry DSN (errors
| then stay in the logs) but logs a warning naming SENTRY_LARAVEL_DSN.
*/

function productionBootWarnings(?string $dsn): array
{
    PushFixtures::configure();
    app()['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'sentry.dsn' => $dsn, 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$warnings) {
        if ($logged->level === 'warning') {
            $warnings[] = $logged->message;
        }
    });

    (new AppServiceProvider(app()))->boot();

    return $warnings;
}

it('boots in production without a Sentry DSN and warns about it', function (?string $dsn) {
    expect(collect(productionBootWarnings($dsn))->contains(fn (string $message) => str_contains($message, 'SENTRY_LARAVEL_DSN')))->toBeTrue();
})->with(['empty' => [''], 'not set' => [null]]);

it('logs no Sentry warning in production with a DSN', function () {
    expect(collect(productionBootWarnings('https://publickey@sentry.example.test/1'))->contains(fn (string $message) => str_contains($message, 'SENTRY_LARAVEL_DSN')))->toBeFalse();
});

/*
| Run I1 task 1: production refuses to boot unless FRONTEND_URLS lists real
| https:// app origins on the API's parent domain (owner Q7: the domain is
| open, so only the shape is enforced). The app and the API must be the same
| site, or the host-only API cookie never reaches the API from the app (risk
| D5). Reverb must not accept every origin, and the app session cookie must be
| Secure (it shares SESSION_SECURE_COOKIE with the console's).
|
| Contract: config('bayanihan.frontend_urls') is a list of origin strings.
*/

function bootFrontendProduction(array $config = []): void
{
    PushFixtures::configure();
    app()['env'] = 'production';
    config($config + [
        'app.debug' => false,
        'app.url' => 'https://api.example.ph',
        'bayanihan.trusted_proxies' => ['10.0.0.0/8'],
        'bayanihan.frontend_urls' => ['https://app.example.ph'],
        'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'],
        'session.secure' => true,
        'session.driver' => 'redis',
        'session.domain' => null,
        'session.path' => '/',
        'session.app_cookie' => '__Host-bayanihan_app_session',
    ]);

    (new AppServiceProvider(app()))->boot();
}

it('boots in production with the app on https://app.example.ph and the API on https://api.example.ph', function () {
    expect(fn () => bootFrontendProduction())->not->toThrow(RuntimeException::class);
});

it('boots in production with two app origins on the API parent domain', function () {
    expect(fn () => bootFrontendProduction(['bayanihan.frontend_urls' => ['https://app.example.ph', 'https://beta.example.ph']]))
        ->not->toThrow(RuntimeException::class);
});

it('refuses to boot in production when FRONTEND_URLS is :dataset', function (array $urls) {
    expect(fn () => bootFrontendProduction(['bayanihan.frontend_urls' => $urls]))
        ->toThrow(RuntimeException::class, 'FRONTEND_URLS');
})->with([
    'empty' => [[]],
    'an empty entry' => [['']],
    'plain http' => [['http://app.example.ph']],
    'one http entry among https ones' => [['https://app.example.ph', 'http://beta.example.ph']],
    'a wildcard' => [['*']],
    'a wildcard host' => [['https://*.example.ph']],
    'with a path' => [['https://app.example.ph/pwa']],
    'with a trailing slash path' => [['https://app.example.ph/']],
    'with a query' => [['https://app.example.ph?x=1']],
    'localhost' => [['https://localhost:5173']],
    'an IPv4 address' => [['https://192.168.1.10']],
    'an IPv6 address' => [['https://[2001:db8::1]']],
    'a .test host' => [['https://app.bayanihan.test']],
    'the API host itself' => [['https://api.example.ph']],
    'another site (cross-site cookie)' => [['https://bayanihan.pages.dev']],
    'a look-alike parent domain' => [['https://app.notexample.ph']],
    'not a URL' => [['app.example.ph']],
]);

it('refuses to boot in production when Reverb accepts every origin', function () {
    expect(fn () => bootFrontendProduction(['reverb.apps.apps.0.allowed_origins' => ['*']]))
        ->toThrow(RuntimeException::class, 'REVERB_ALLOWED_ORIGINS');
});

it('refuses to boot in production when the app session cookie is not Secure (:dataset)', function (mixed $secure) {
    expect(fn () => bootFrontendProduction(['session.secure' => $secure]))
        ->toThrow(RuntimeException::class, 'SESSION_SECURE_COOKIE');
})->with(['not set' => [null], 'false' => [false]]);

it('boots outside production with the local http frontend origins', function () {
    config([
        'app.debug' => false,
        'bayanihan.push.driver' => 'log',
        'bayanihan.frontend_urls' => ['http://app.bayanihan.test', 'http://localhost:5173'],
        'reverb.apps.apps.0.allowed_origins' => ['*'],
        'session.secure' => null,
    ]);

    expect(fn () => (new AppServiceProvider($this->app))->boot())->not->toThrow(RuntimeException::class);
});

/*
| Fix round 1: the session store, cookie scope and API host shape production
| needs for the app session to last its 30 days and stay host-only.
*/

it('refuses to boot in production when sessions are not in Redis (:dataset)', function (string $driver) {
    expect(fn () => bootFrontendProduction(['session.driver' => $driver]))
        ->toThrow(RuntimeException::class, 'SESSION_DRIVER');
})->with(['database', 'file', 'array', 'cookie']);

it('refuses to boot in production when the session cookie has a Domain (:dataset)', function (string $domain) {
    expect(fn () => bootFrontendProduction(['session.domain' => $domain]))
        ->toThrow(RuntimeException::class, 'SESSION_DOMAIN');
})->with(['the parent domain' => ['.example.ph'], 'the API host' => ['api.example.ph']]);

it('refuses to boot in production when the app session cookie is :dataset', function (string $name) {
    expect(fn () => bootFrontendProduction(['session.app_cookie' => $name]))
        ->toThrow(RuntimeException::class, 'APP_SESSION_COOKIE');
})->with([
    'the console cookie' => ['bayanihan-session'],
    'without the __Host- prefix' => ['bayanihan_app_session'],
    'with a __Secure- prefix only' => ['__Secure-bayanihan_app_session'],
]);

it('refuses to boot in production when APP_URL is an apex domain (:dataset)', function (string $api, string $app) {
    expect(fn () => bootFrontendProduction(['app.url' => $api, 'bayanihan.frontend_urls' => [$app], 'reverb.apps.apps.0.allowed_origins' => [(string) parse_url($app, PHP_URL_HOST)]]))
        ->toThrow(RuntimeException::class, 'APP_URL');
})->with([
    'a two-label domain' => ['https://bayanihan.ph', 'https://app.bayanihan.ph'],
    'a domain under com.ph' => ['https://bayanihan.com.ph', 'https://app.bayanihan.com.ph'],
    'a domain under mil.ph' => ['https://bayanihan.mil.ph', 'https://app.bayanihan.mil.ph'],
    'a domain under ngo.ph' => ['https://bayanihan.ngo.ph', 'https://app.bayanihan.ngo.ph'],
    'a domain under i.ph' => ['https://bayanihan.i.ph', 'https://app.bayanihan.i.ph'],
]);

it('boots in production with the API under a second-level suffix', function () {
    expect(fn () => bootFrontendProduction([
        'app.url' => 'https://api.bayanihan.com.ph',
        'bayanihan.frontend_urls' => ['https://app.bayanihan.com.ph'],
        'reverb.apps.apps.0.allowed_origins' => ['app.bayanihan.com.ph'],
    ]))->not->toThrow(RuntimeException::class);
});

it('refuses to boot in production when Reverb allows a host that is not a frontend host (:dataset)', function (array $origins) {
    expect(fn () => bootFrontendProduction(['reverb.apps.apps.0.allowed_origins' => $origins]))
        ->toThrow(RuntimeException::class, 'REVERB_ALLOWED_ORIGINS');
})->with([
    'another host' => [['ws.example.ph']],
    'one extra host' => [['app.example.ph', 'evil.example']],
    'a wildcard host' => [['*.example.ph']],
]);

it('refuses to boot in production when the session cookie path is not / (:dataset)', function (string $path) {
    expect(fn () => bootFrontendProduction(['session.path' => $path]))
        ->toThrow(RuntimeException::class, 'SESSION_PATH');
})->with(['/api', '/admin/']);
