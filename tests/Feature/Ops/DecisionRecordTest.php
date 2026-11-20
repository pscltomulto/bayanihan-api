<?php

/*
| Phase 10 plan task 1 (and task 6 for the queue audit): decision 0010 records
| the owner's answers Q1–Q12, the conflicts D1–D9, the scrub list, the
| retention periods and the queued-job encryption audit.
*/

function decision0010(): string
{
    $file = base_path('docs/decisions/0010-phase-10-hardening.md');
    expect(is_file($file))->toBeTrue('docs/decisions/0010-phase-10-hardening.md is missing');

    return (string) file_get_contents($file);
}

it('records every owner answer and every doc conflict', function () {
    $doc = decision0010();

    foreach ([...array_map(fn (int $n) => "Q{$n}", range(1, 12)), ...array_map(fn (int $n) => "D{$n}", range(1, 9))] as $item) {
        expect($doc)->toMatch('/\b'.$item.'\b/');
    }
});

it('lists the whole scrub list', function () {
    $doc = decision0010();

    foreach ([
        'phone', 'legal_name', 'birth_date', 'code', 'otp', 'password', 'password_confirmation', 'current_password', 'token',
        'access_token', 'fcm_token', 'authorization', 'cookie', 'x-xsrf-token', 'idempotency-key', 'account_number', 'account_name',
        'id_image_path', 'selfie_path', 'image', 'photo', 'photos', 'lat', 'lng', 'latitude', 'longitude', 'exact_location',
        'location', 'address_note', 'payload', 'two_factor_secret', 'two_factor_recovery_codes', 'recovery_code',
    ] as $key) {
        expect($doc)->toContain("`{$key}`");
    }
});

it('records the retention periods and the settings that hold them', function () {
    expect(decision0010())
        ->toContain('timers.id_image_purge_days')
        ->toContain('retention.invalid_webhook_days')
        ->toContain('retention.webhook_payload_days')
        ->toContain('{"pruned": true}')
        ->toMatch('/\b90\b/')
        ->toMatch('/\b180\b/')
        ->toMatch('/\b30\b/');
});

it('records the queued job and notification encryption audit', function () {
    expect(decision0010())->toContain('ShouldBeEncrypted')->toContain('SendOtpCode')->toContain('NewSignIn');
});

it('documents where the maintenance credentials live, the php.ini trace setting and the Horizon step-up in docs/ops.md', function () {
    $file = base_path('docs/ops.md');
    expect(is_file($file))->toBeTrue('docs/ops.md is missing');

    expect((string) file_get_contents($file))
        ->toMatch('/DB_MAINT_\*.{0,200}scheduler host/is')
        ->toContain('zend.exception_ignore_args = On')
        ->toContain('/admin/user/confirm-password');
});
