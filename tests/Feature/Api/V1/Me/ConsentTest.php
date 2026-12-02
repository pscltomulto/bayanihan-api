<?php

use App\Enums\UserStatus;
use App\Models\Consent;
use App\Models\User;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;
use Tests\Support\ExhaustedRateLimiter;

/*
| Run I1b task 3: POST /api/v1/me/consents and the consent block on /me
| (decision 0012, Q4–Q7).
|
| Contract:
| - MeResource.consent = {required, terms_version, privacy_version,
|   accepted_at}: the current config versions; required unless both are
|   accepted; accepted_at the ISO 8601 UTC time they were, else null.
| - otp/verify (token and web session) returns it inside user.
| - POST /me/consents {terms_version, privacy_version} with the current
|   versions → 200 MeResource, two rows with the request's ip and user agent;
|   a repeat adds nothing. A missing or old version → 422 VALIDATION_FAILED on
|   that field, nothing stored. Suspended users may accept; guests 401,
|   closed 403; a web session needs X-CSRF-TOKEN; throttle:profile-writes.
*/

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function acceptBody(array $overrides = []): array
{
    return $overrides + [
        'terms_version' => (string) config('bayanihan.legal.terms_version'),
        'privacy_version' => (string) config('bayanihan.legal.privacy_version'),
    ];
}

function postConsents(User $user, array $body, array $headers = [])
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->postJson('/api/v1/me/consents', $body, $headers);
}

it('shows a new token sign-in that consent is required, with the current versions', function () {
    test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $code = $this->otp->lastCodeFor('+639171234567');

    $response = $this->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => $code])->assertOk();

    expect($response->json('data.user.consent'))->toBe([
        'required' => true,
        'terms_version' => config('bayanihan.legal.terms_version'),
        'privacy_version' => config('bayanihan.legal.privacy_version'),
        'accepted_at' => null,
    ]);
});

it('shows a new web session sign-in that consent is required', function () {
    Browser::useDatabaseSessions();

    $response = (new Browser)->signIn('+639171234568')->assertOk();

    expect($response->json('data.user.consent.required'))->toBeTrue()
        ->and($response->json('data.user.consent.accepted_at'))->toBeNull();
});

it('records both acceptances with the address and user agent and returns the profile', function () {
    $this->freezeSecond();
    $user = User::factory()->withoutConsent()->create();

    $response = postConsents($user, acceptBody(), ['User-Agent' => 'BayanihanPWA/1.0'])->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS)
        ->and($response->json('data.consent.required'))->toBeFalse()
        ->and($response->json('data.consent.accepted_at'))->toBe(now()->utc()->toIso8601ZuluString())->toMatch(AuthFixtures::ISO_Z);

    $rows = Consent::query()->where('user_id', $user->id)->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('kind')->map->value->all())->toEqualCanonicalizing(['terms', 'privacy'])
        ->and($rows->pluck('ip')->unique()->all())->toBe(['127.0.0.1'])
        ->and($rows->pluck('user_agent')->unique()->all())->toBe(['BayanihanPWA/1.0']);
});

it('adds nothing when the user accepts again', function () {
    $user = User::factory()->withoutConsent()->create();

    postConsents($user, acceptBody())->assertOk();
    postConsents($user, acceptBody())->assertOk()->assertJsonPath('data.consent.required', false);

    expect(Consent::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('refuses a missing or old version with 422 and stores nothing', function (array $body, string $field) {
    $user = User::factory()->withoutConsent()->create();

    $response = postConsents($user, $body);

    AuthFixtures::assertValidationError($response, $field);
    expect(Consent::query()->where('user_id', $user->id)->count())->toBe(0);
})->with([
    'missing terms' => fn () => [['privacy_version' => (string) config('bayanihan.legal.privacy_version')], 'terms_version'],
    'missing privacy' => fn () => [['terms_version' => (string) config('bayanihan.legal.terms_version')], 'privacy_version'],
    'old terms' => fn () => [acceptBody(['terms_version' => '2020-01-01']), 'terms_version'],
    'old privacy' => fn () => [acceptBody(['privacy_version' => '2020-01-01']), 'privacy_version'],
    'not a string' => fn () => [acceptBody(['terms_version' => ['2026-12-01']]), 'terms_version'],
]);

it('tells the app to reload the text when a version is out of date', function () {
    $response = postConsents(User::factory()->withoutConsent()->create(), acceptBody(['terms_version' => '2020-01-01']));

    expect($response->json('errors.terms_version.0'))->toBe('These terms have been updated. Reload and read them again.');
});

it('lets a suspended user accept', function () {
    $user = User::factory()->withoutConsent()->create(['status' => UserStatus::Suspended]);

    postConsents($user, acceptBody())->assertOk()->assertJsonPath('data.consent.required', false);
});

it('refuses a guest with 401 and a closed account with 403', function () {
    assertErrorShape($this->postJson('/api/v1/me/consents', acceptBody()), 401, 'UNAUTHENTICATED');

    $user = User::factory()->withoutConsent()->create();
    $token = AuthFixtures::token($user);
    $user->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape($this->withToken($token)->postJson('/api/v1/me/consents', acceptBody()), 403, 'ACCOUNT_CLOSED');
    expect(Consent::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses a web session without X-CSRF-TOKEN like every other write', function () {
    Browser::useDatabaseSessions();
    $browser = new Browser;
    $browser->signIn('+639171234569')->assertOk();

    assertErrorShape($browser->withoutCsrfToken()->json('POST', '/api/v1/me/consents', acceptBody(), withCsrf: false), 419, 'PAGE_EXPIRED');
    expect(Consent::query()->count())->toBe(0);

    $browser->csrf();
    $browser->json('POST', '/api/v1/me/consents', acceptBody())->assertOk();
    expect(Consent::query()->count())->toBe(2);
});

it('makes consent required again on GET /me after a version bump', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);

    $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.consent.required', false);

    config()->set('bayanihan.legal.privacy_version', '2027-02-01');
    app('auth')->forgetGuards();

    $response = $this->withToken($token)->getJson('/api/v1/me')->assertOk();

    expect($response->json('data.consent'))->toBe([
        'required' => true,
        'terms_version' => config('bayanihan.legal.terms_version'),
        'privacy_version' => '2027-02-01',
        'accepted_at' => null,
    ]);
});

it('answers 429 with Retry-After once profile-writes is used up', function () {
    ExhaustedRateLimiter::install();

    $response = postConsents(User::factory()->withoutConsent()->create(), acceptBody());

    AuthFixtures::assertThrottled($response);
    expect($response->json('errors.retry_after'))->toBeInt()->toBeGreaterThan(0);
});

it('puts the route behind throttle:profile-writes', function () {
    expect(app('router')->getRoutes()->getByName('api.v1.me.consents.store')->gatherMiddleware())->toContain('throttle:profile-writes');
});

it('blocks posting with consent_required before the tier reason, and suspension still wins', function (string $state, string $reason) {
    $user = match ($state) {
        'tier 1' => User::factory()->tier1()->withoutConsent()->create(),
        'tier 0' => User::factory()->withoutConsent()->create(),
        'suspended' => User::factory()->tier1()->withoutConsent()->create(['status' => UserStatus::Suspended]),
    };

    $me = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk();

    expect($me->json('data.can_post'))->toBeFalse()
        ->and($me->json('data.post_blocked_reason'))->toBe($reason);
})->with([
    'tier 1' => ['tier 1', 'consent_required'],
    'tier 0' => ['tier 0', 'consent_required'],
    'suspended' => ['suspended', 'suspended'],
]);

it('lets a tier 1 user post once the terms are accepted', function () {
    $user = User::factory()->tier1()->withoutConsent()->create();

    postConsents($user, acceptBody())->assertOk()
        ->assertJsonPath('data.can_post', true)
        ->assertJsonPath('data.post_blocked_reason', null);
});
