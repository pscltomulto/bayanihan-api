<?php

use App\Providers\AppServiceProvider;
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
    config(['app.debug' => false]);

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
    config(['app.debug' => false]);

    (new AppServiceProvider($this->app))->boot();

    expect($this->app->make(PushSender::class))->toBeInstanceOf(FcmPushSender::class);
});
