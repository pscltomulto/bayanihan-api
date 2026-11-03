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

it('allows the fcm push driver in production', function () {
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false]);

    (new AppServiceProvider($this->app))->boot();

    expect($this->app->make(PushSender::class))->toBeInstanceOf(FcmPushSender::class);
});
