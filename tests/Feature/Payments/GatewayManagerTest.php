<?php

use App\Enums\PaymentProvider;
use App\Payments\FakeGateway;
use App\Payments\PaymentGatewayManager;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Plan task 2: PaymentGatewayManager::for(PaymentProvider) / ::default() (from
| bayanihan.payments.driver) call PaymentProvider::assertUsable() on every
| resolve (decision 0001 #12), so the fake is refused in production however it
| is reached, a driver swapped in by extend() included.
|
| Contract assumed: the manager is a container singleton; extend(PaymentProvider,
| Closure(): PaymentGateway) replaces a provider's driver (Laravel manager style).
*/

beforeEach(fn () => PF::boot());

it('resolves the fake gateway for the fake provider in testing', function () {
    expect(app(PaymentGatewayManager::class)->for(PaymentProvider::Fake))->toBeInstanceOf(FakeGateway::class);
});

it('is one instance per application', function () {
    expect(app(PaymentGatewayManager::class))->toBe(app(PaymentGatewayManager::class));
});

it('resolves the default driver from bayanihan.payments.driver', function () {
    config(['bayanihan.payments.driver' => 'fake']);

    expect(app(PaymentGatewayManager::class)->default())->toBeInstanceOf(FakeGateway::class);
});

it('allows the fake in :dataset', function (string $env) {
    $this->app['env'] = $env;

    expect(app(PaymentGatewayManager::class)->for(PaymentProvider::Fake))->toBeInstanceOf(FakeGateway::class);
})->with(['local', 'testing', 'staging']);

it('refuses the fake in :dataset, through for() and default()', function (string $env) {
    $this->app['env'] = $env;
    $manager = app(PaymentGatewayManager::class);

    expect(fn () => $manager->for(PaymentProvider::Fake))->toThrow(LogicException::class)
        ->and(fn () => $manager->default())->toThrow(LogicException::class);
})->with(['production', 'prod', 'live']);

it('checks the environment on every resolve, not once', function () {
    $manager = app(PaymentGatewayManager::class);
    $manager->for(PaymentProvider::Fake);

    $this->app['env'] = 'production';

    expect(fn () => $manager->for(PaymentProvider::Fake))->toThrow(LogicException::class);
});

it('still refuses the fake provider in production when a driver was swapped in with extend()', function () {
    RecordingGateway::install();
    expect(app(PaymentGatewayManager::class)->for(PaymentProvider::Fake))->toBeInstanceOf(RecordingGateway::class);

    $this->app['env'] = 'production';

    expect(fn () => app(PaymentGatewayManager::class)->for(PaymentProvider::Fake))->toThrow(LogicException::class);
});

it('refuses the fake gateway while its webhook secret is :dataset', function (?string $secret) {
    config(['bayanihan.payments.fake.webhook_secret' => $secret]);
    app()->forgetInstance(PaymentGatewayManager::class);
    app()->forgetInstance(FakeGateway::class);

    expect(fn () => app(PaymentGatewayManager::class)->for(PaymentProvider::Fake)->verifyWebhook('{}', ['fake-signature' => ['t=1,v1=00']]))
        ->toThrow(LogicException::class);
})->with(['empty' => [''], 'not set' => [null]]);
