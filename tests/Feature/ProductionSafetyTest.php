<?php

use App\Providers\AppServiceProvider;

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
