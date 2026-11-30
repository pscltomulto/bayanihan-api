<?php

use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;

/*
| Run I1 task 2: the API is stateful for the PWA's origin, on its own cookie.
|
| Contract:
| - GET /api/v1/auth/csrf answers {"data":{"csrf_token": <40 chars>}} and
|   starts the app session: cookie bayanihan_app_session, HttpOnly,
|   SameSite=Lax, host-only (no Domain), 120 minutes until signed in and
|   30 days after (owner Q1; fix round 1). It sets no
|   XSRF-TOKEN cookie (owner Q2: the token travels in the body) and never the
|   console's cookie.
| - Writes from the app origin need X-CSRF-TOKEN matching the session; a
|   refusal is 419 PAGE_EXPIRED in the API envelope. Sec-Fetch-Site:
|   same-site is not trusted in place of the token.
| - A request with no Origin/Referer, or a Referer on the API's own /docs,
|   is a token client: no session cookie, no CSRF check.
| - The console keeps its own cookie and lifetime (120 minutes); alternating
|   API and console requests in one test never mixes the names (risk D1/D2).
|
| Risk D3: Laravel skips CSRF verification while running unit tests. The
| refusal tests below can only pass once the API's CSRF middleware stops
| skipping in tests (the plan's ValidateApiCsrfToken::runningUnitTests()).
*/

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
    $this->adminCookie = config('session.cookie');
    Browser::useDatabaseSessions();
});

function otpRequest(Browser $browser, string $phone = '+639171234567', array $headers = []): TestResponse
{
    return $browser->json('POST', AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => AuthFixtures::device()] + $headers);
}

// --- GET /auth/csrf --------------------------------------------------------------------------

it('answers GET /auth/csrf from the app origin with a 40 character token', function () {
    $response = (new Browser)->csrf()->assertOk();

    expect(array_keys($response->json()))->toBe(['data'])
        ->and(array_keys($response->json('data')))->toBe(['csrf_token'])
        ->and($response->json('data.csrf_token'))->toBeString()->toHaveLength(40);
});

it('starts the app session on its own cookie: HttpOnly, SameSite=Lax, host-only, for 120 minutes before sign-in', function () {
    $this->freezeSecond();

    $response = (new Browser)->csrf()->assertOk();

    $cookie = Browser::setCookie($response, Browser::APP_COOKIE);
    expect($cookie)->not->toBeNull('bayanihan_app_session was not set')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp());
});

it('gives the app session its 30 days once signed in, and keeps them on the next request', function () {
    $this->freezeSecond();
    $browser = new Browser;

    $signIn = $browser->signIn(User::factory()->create())->assertOk();
    $next = $browser->get('/api/v1/me')->assertOk();

    expect(Browser::setCookie($signIn, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp())
        ->and(Browser::setCookie($next, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp());
});

it('falls back to 120 minutes after the browser signs out', function () {
    $this->freezeSecond();
    $browser = new Browser;
    $browser->signIn(User::factory()->create())->assertOk();

    $response = $browser->json('DELETE', '/api/v1/auth/token')->assertNoContent();

    expect(Browser::setCookie($response, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp());
});

it('gives cookieless requests with a spoofed app Origin only guest sessions', function () {
    $this->freezeSecond();

    foreach (range(1, 3) as $i) {
        $response = (new Browser)->get(Browser::CSRF_URL)->assertOk();

        expect(Browser::setCookie($response, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp(), "request {$i}");
    }
});

it('sets neither an XSRF-TOKEN cookie nor the console cookie on GET /auth/csrf', function () {
    $response = (new Browser)->csrf()->assertOk();

    expect(Browser::setCookieNames($response))->toBe([Browser::APP_COOKIE]);
});

it('answers the same token for the same session and a different one for another browser', function () {
    $first = new Browser;
    $token = $first->csrf()->json('data.csrf_token');

    expect($first->csrf()->json('data.csrf_token'))->toBe($token)
        ->and((new Browser)->csrf()->json('data.csrf_token'))->not->toBe($token);
});

// --- CSRF on writes --------------------------------------------------------------------------

it('refuses a write from the app origin without X-CSRF-TOKEN with 419 PAGE_EXPIRED and stores no code', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();

    $response = otpRequest($browser->withoutCsrfToken());

    assertErrorShape($response, 419, 'PAGE_EXPIRED');
    expect(OtpCode::query()->count())->toBe(0)
        ->and($this->otp->sent())->toBe([]);
});

it('refuses a write carrying the token of another session with 419', function () {
    $mine = new Browser;
    $mine->csrf()->assertOk();
    $other = new Browser;
    $other->csrf()->assertOk();
    $mine->csrfToken = $other->csrfToken;

    assertErrorShape(otpRequest($mine), 419, 'PAGE_EXPIRED');
    expect(OtpCode::query()->count())->toBe(0);
});

it('accepts a write from the app origin with the session\'s token', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();

    otpRequest($browser)->assertStatus(202);

    expect(OtpCode::query()->count())->toBe(1);
});

it('does not trust Sec-Fetch-Site: same-site in place of the token', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();

    $response = otpRequest($browser->withoutCsrfToken(), headers: ['Sec-Fetch-Site' => 'same-site']);

    assertErrorShape($response, 419, 'PAGE_EXPIRED');
    expect(OtpCode::query()->count())->toBe(0);
});

it('refuses a write from the app origin that has no session cookie yet', function () {
    assertErrorShape(otpRequest(new Browser), 419, 'PAGE_EXPIRED');
});

// --- Token clients stay stateless ------------------------------------------------------------

it('starts no session and needs no CSRF token for a request without Origin or Referer', function () {
    $browser = new Browser(origin: null);

    $response = otpRequest($browser)->assertStatus(202);

    expect(Browser::setCookieNames($response))->toBe([]);
});

it('treats a request from the API\'s own /docs page as a token client', function () {
    $browser = new Browser(origin: null);

    $response = otpRequest($browser, headers: ['Referer' => rtrim((string) config('app.url'), '/').'/docs'])->assertStatus(202);

    expect(Browser::setCookieNames($response))->toBe([]);
});

it('starts no session for a request from an origin that is not a frontend', function () {
    $browser = new Browser(origin: 'https://evil.example');

    $response = $browser->get(Browser::CSRF_URL);

    assertErrorShape($response, 403, 'NOT_A_WEB_APP_ORIGIN');
    expect(Browser::setCookieNames($response))->not->toContain(Browser::APP_COOKIE)
        ->and(Browser::setCookieNames($response))->not->toContain($this->adminCookie);
});

// --- The console keeps its own cookie --------------------------------------------------------

it('keeps the console on bayanihan-session for 120 minutes', function () {
    $this->freezeSecond();

    $response = test()->get('/admin/login')->assertOk();

    $cookie = Browser::setCookie($response, $this->adminCookie);
    expect($this->adminCookie)->toBe('bayanihan-session')
        ->and($cookie)->not->toBeNull()
        ->and($cookie->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp())
        ->and(Browser::setCookieNames($response))->not->toContain(Browser::APP_COOKIE);
});

it('never mixes the cookie names when API and console requests alternate', function () {
    $app = new Browser;
    $console = new Browser(origin: null);

    foreach (range(1, 3) as $round) {
        $api = $app->csrf()->assertOk();
        expect(Browser::setCookieNames($api))->toBe([Browser::APP_COOKIE], "API round {$round}");

        $admin = $console->form('GET', '/admin/login')->assertOk();
        expect(Browser::setCookieNames($admin))->toContain($this->adminCookie)
            ->and(Browser::setCookieNames($admin))->not->toContain(Browser::APP_COOKIE, "console round {$round}");
        expect(Browser::setCookie($admin, $this->adminCookie)->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp());
    }

    expect(config('session.cookie'))->toBe($this->adminCookie)
        ->and((int) config('session.lifetime'))->toBe(120);
});

it('keeps the app session id stable across requests of one browser', function () {
    $browser = new Browser;
    $browser->csrf()->assertOk();
    $id = $browser->sessionId();

    test()->get('/admin/login')->assertOk();
    $browser->csrf()->assertOk();

    expect($id)->not->toBeNull()
        ->and($browser->sessionId())->toBe($id);
});

it('gives a cookieless write refused for CSRF only a guest session', function () {
    $this->freezeSecond();

    $response = otpRequest(new Browser);

    assertErrorShape($response, 419, 'PAGE_EXPIRED');
    expect(Browser::setCookie($response, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addMinutes(120)->getTimestamp());
});

it('keeps a signed-in session at 30 days when one of its writes is refused for CSRF', function () {
    $this->freezeSecond();
    $browser = new Browser;
    $browser->signIn(User::factory()->create())->assertOk();

    $response = $browser->copy()->withoutCsrfToken()->json('DELETE', '/api/v1/auth/token');

    assertErrorShape($response, 419, 'PAGE_EXPIRED');
    expect(Browser::setCookie($response, Browser::APP_COOKIE)?->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp());
    $browser->get('/api/v1/me')->assertOk();
});
