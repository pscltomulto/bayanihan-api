<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Services\Push\FcmPushSender;
use App\Services\Push\PushSender;
use Tests\Support\PushFixtures;

it('refuses to boot in production with APP_DEBUG on', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => true]);

    (new AppServiceProvider($this->app))->boot();
})->throws(RuntimeException::class, 'APP_DEBUG must be false in production.');

it('boots in production with APP_DEBUG off', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8']]);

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
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8']]);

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
