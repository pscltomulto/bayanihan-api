<?php

use App\Enums\UserStatus;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use App\Notifications\NewSignIn;
use App\Support\Settings;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;

/*
| Run I1 task 3: OTP verify from the PWA's origin starts a cookie session
| instead of issuing a token (decision 0012 #4: no bearer token in browser
| storage). Callers without a frontend Origin/Referer keep getting a token
| (owner Q3).
|
| Contract (browser): 200 {"data":{"is_new","csrf_token","user"}}, no
| `token` key, no personal_access_tokens row; the session id is regenerated
| (no fixation) and the CSRF token rotated; users.session_version is stored
| in the session. Every refusal keeps the token path's status and code.
*/

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
    Browser::useDatabaseSessions();
});

/**
 * The PWA's whole sign-in: CSRF token, code request, code entry.
 *
 * @param  array<string, mixed>  $extra
 */
function browserSignIn(Browser $browser, string $phone = '+639171234567', array $extra = []): TestResponse
{
    $browser->csrf()->assertOk();
    $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $code = test()->otp->lastCodeFor($phone);

    $response = $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => $code] + $extra);

    if (is_string($token = $response->json('data.csrf_token'))) {
        $browser->csrfToken = $token;
    }

    return $response;
}

// --- Success ---------------------------------------------------------------------------------

it('signs a browser in with is_new, a new csrf_token and the Me profile, and no token', function () {
    $browser = new Browser;

    $response = browserSignIn($browser)->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(['is_new', 'csrf_token', 'user'])
        ->and($response->json('data.is_new'))->toBeTrue()
        ->and($response->json('data.csrf_token'))->toBeString()->toHaveLength(40)
        ->and(array_keys($response->json('data.user')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS)
        ->and($response->json('data.user.phone'))->toBe('+639171234567')
        ->and((string) $response->getContent())->not->toContain('bayn_');
});

it('issues no personal access token to a browser', function () {
    browserSignIn(new Browser)->assertOk();

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('answers GET /me from the session cookie for the signed-in user', function () {
    $browser = new Browser;
    $ulid = browserSignIn($browser)->assertOk()->json('data.user.ulid');

    $browser->get('/api/v1/me')->assertOk()->assertJsonPath('data.ulid', $ulid);
});

it('rotates the CSRF token at sign-in and refuses the old one on the next write', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    $before = $browser->csrfToken;
    $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $after = $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => $this->otp->lastCodeFor('+639171234567')])
        ->assertOk()->json('data.csrf_token');

    expect($after)->not->toBe($before);

    $browser->csrfToken = $before;
    assertErrorShape($browser->json('POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-1', 'platform' => 'android']), 419, 'PAGE_EXPIRED');

    $browser->csrfToken = $after;
    $browser->json('POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-1', 'platform' => 'android'])->assertCreated();
});

// --- Session fixation --------------------------------------------------------------------------

it('gives the browser a new session id at sign-in', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    $before = $browser->sessionId();
    $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);

    $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => $this->otp->lastCodeFor('+639171234567')])->assertOk();

    expect($before)->not->toBeNull()
        ->and($browser->sessionId())->not->toBeNull()
        ->and($browser->sessionId())->not->toBe($before);
});

it('leaves the pre-sign-in cookie unauthenticated', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    $preLogin = $browser->copy();
    $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => $this->otp->lastCodeFor('+639171234567')])->assertOk();

    $browser->get('/api/v1/me')->assertOk();
    assertErrorShape($preLogin->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('stores the user\'s session_version in the session at sign-in', function () {
    expect(Schema::hasColumn('users', 'session_version'))->toBeTrue();
    $user = User::factory()->create(['phone' => '+639171234567']);
    $user->forceFill(['session_version' => 7])->save();
    $browser = new Browser;

    $browser->signIn($user)->assertOk();

    $browser->get('/api/v1/me')->assertOk();
    $user->forceFill(['session_version' => 8])->save();
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

// --- Accounts ----------------------------------------------------------------------------------

it('queues one NewSignIn for an existing account, named after device_name', function () {
    Notification::fake();
    $user = User::factory()->create(['phone' => '+639171234567']);

    browserSignIn(new Browser, extra: ['device_name' => 'Chrome on Android'])->assertOk();

    Notification::assertSentToTimes($user, NewSignIn::class, 1);
    Notification::assertSentTo($user, NewSignIn::class, fn (NewSignIn $notice) => (fn () => $this->tokenName)->call($notice) === 'Chrome on Android');
});

it('names the NewSignIn notice "app" without a device_name', function () {
    Notification::fake();
    $user = User::factory()->create(['phone' => '+639171234567']);

    browserSignIn(new Browser)->assertOk();

    Notification::assertSentTo($user, NewSignIn::class, fn (NewSignIn $notice) => (fn () => $this->tokenName)->call($notice) === 'app');
});

it('sends no NewSignIn for a new account and creates its wallet and stats', function () {
    Notification::fake();

    $response = browserSignIn(new Browser)->assertOk();

    $user = User::query()->where('phone', '+639171234567')->sole();
    expect($response->json('data.is_new'))->toBeTrue()
        ->and(Wallet::query()->whereKey($user->id)->exists())->toBeTrue()
        ->and(UserStats::query()->whereKey($user->id)->exists())->toBeTrue();
    Notification::assertNothingSent();
});

it('refuses a closed account with 403 ACCOUNT_CLOSED and leaves the browser signed out', function () {
    $user = User::factory()->create(['phone' => '+639171234567']);
    $user->forceFill(['status' => UserStatus::Closed])->save();
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode($user->phone, Browser::CODE);

    $response = $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => $user->phone, 'code' => Browser::CODE]);

    assertErrorShape($response, 403, 'ACCOUNT_CLOSED');
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('refuses the platform phone with 403 ACCOUNT_CLOSED and leaves the browser signed out', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    $phone = (string) config('bayanihan.platform_user_phone');
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode($phone, Browser::CODE);

    assertErrorShape($browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => Browser::CODE]), 403, 'ACCOUNT_CLOSED');
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

// --- Refusals match the token path ---------------------------------------------------------------

it('refuses a wrong code from a browser with 422 OTP_INVALID and attempts_left', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode('+639171234567', Browser::CODE);

    $response = $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '654321']);

    assertErrorShape($response, 422, 'OTP_INVALID');
    expect($response->json('errors.attempts_left'))->toBe(4);
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('refuses an expired code from a browser with 422 OTP_EXPIRED', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode('+639171234567', Browser::CODE);
    $this->travel(6)->minutes();

    assertErrorShape($browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => Browser::CODE]), 422, 'OTP_EXPIRED');
});

it('refuses a locked code from a browser with 429 OTP_LOCKED', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode('+639171234567', Browser::CODE);

    foreach (range(1, 5) as $i) {
        $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '654321'])->assertStatus(422);
    }

    AuthFixtures::assertThrottled($browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => Browser::CODE]), 'OTP_LOCKED');
});

it('applies the per IP verify limit to a browser the same as a token client', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['otp_verify_per_ip_hour' => 1] + $limits->value])->save();
    Settings::flush();
    $browser = new Browser;
    $browser->csrf()->assertOk();
    AuthFixtures::issueCode('+639171234567', Browser::CODE);

    $browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '654321'])->assertStatus(422);

    AuthFixtures::assertThrottled($browser->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => Browser::CODE]));
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('applies the per phone code limit to a browser the same as a token client', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();

    foreach (range(1, 3) as $i) {
        $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device($i)])->assertStatus(202);
        $this->travel(61)->seconds();
    }

    AuthFixtures::assertThrottled($browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device(4)]));
});

// --- Token callers unchanged --------------------------------------------------------------------

it('still answers a verify without Origin with a token and no csrf_token', function () {
    AuthFixtures::issueCode('+639171234567', Browser::CODE);

    $response = (new Browser(origin: null))->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => Browser::CODE])->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(['token', 'is_new', 'user'])
        ->and($response->json('data.token'))->toStartWith('bayn_')
        ->and(Browser::setCookieNames($response))->toBe([])
        ->and(PersonalAccessToken::query()->count())->toBe(1);
});
