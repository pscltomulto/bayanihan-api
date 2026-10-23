<?php

use App\Contracts\OtpSender;
use App\Services\Otp\FakeOtpSender;
use App\Services\Otp\LogOtpSender;

/**
 * Resolve OtpSender fresh, after the driver or environment changed.
 */
function resolveOtpSender(): OtpSender
{
    app()->forgetInstance(OtpSender::class);

    return app(OtpSender::class);
}

it('defaults the OTP driver to log outside production', function () {
    expect(config('bayanihan.otp.driver'))->toBe('log');
});

it('resolves the log driver to LogOtpSender', function () {
    config(['bayanihan.otp.driver' => 'log']);

    expect(resolveOtpSender())->toBeInstanceOf(LogOtpSender::class);
});

it('resolves the fake driver to FakeOtpSender', function () {
    config(['bayanihan.otp.driver' => 'fake']);

    expect(resolveOtpSender())->toBeInstanceOf(FakeOtpSender::class);
});

it('refuses the log driver in production so codes never reach the logs', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.otp.driver' => 'log']);

    resolveOtpSender();
})->throws(RuntimeException::class);

it('refuses the fake driver in production', function () {
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.otp.driver' => 'fake']);

    resolveOtpSender();
})->throws(RuntimeException::class);

it('refuses an unknown driver', function () {
    config(['bayanihan.otp.driver' => 'carrier-pigeon']);

    resolveOtpSender();
})->throws(InvalidArgumentException::class);

it('captures sent codes per phone in FakeOtpSender', function () {
    $fake = new FakeOtpSender;

    $fake->send('+639171234567', '111111');
    $fake->send('+639171234567', '222222');
    $fake->send('+639179999999', '333333');

    expect($fake->lastCodeFor('+639171234567'))->toBe('222222')
        ->and($fake->sentTo('+639171234567'))->toBe(['111111', '222222'])
        ->and($fake->lastCodeFor('+639170000000'))->toBeNull()
        ->and($fake->sentTo('+639170000000'))->toBe([])
        ->and($fake->sent())->toHaveCount(3);
});
