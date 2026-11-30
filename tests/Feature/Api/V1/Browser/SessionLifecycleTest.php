<?php

use App\Enums\UserStatus;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;

/*
| Run I1 task 4: signing out, signing out everywhere, closed and suspended
| accounts, for cookie sessions; the console and the app never share a session.
|
| Contract:
| - DELETE /auth/token on a session ends that session (204); other sessions
|   and the user's tokens keep working.
| - POST /auth/tokens/revoke-all deletes devices and tokens, bumps
|   users.session_version and ends the current session; every other session
|   of that user then answers 401 UNAUTHENTICATED.
| - A closed account on a session: 403 ACCOUNT_CLOSED once, the session is
|   ended, then 401. A suspended one: reads 200, writes 403 ACCOUNT_SUSPENDED.
| - The app session lasts 30 days idle (owner Q1).
| - Risk D4: with a cookie session Sanctum hands the user a TransientToken,
|   which has neither delete() nor getKey(). The `TransientToken` tests below
|   reach RejectClosedAccount, AuthService::signOut and DeviceController with
|   one (actingAs on the web guard is exactly how Sanctum's guard produces it)
|   and answer 500 today.
*/

beforeEach(function () {
    A::boot();
    Browser::useDatabaseSessions();
});

function signedInBrowser(User $user): Browser
{
    $browser = new Browser;
    $browser->signIn($user)->assertOk();
    expect($browser->sessionId())->not->toBeNull('the sign-in started no app session');

    return $browser;
}

function tokenCall(User $user, string $method, string $uri, ?string $token = null, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token ?? AuthFixtures::token($user))->json($method, $uri, $data);
}

// --- Sign out --------------------------------------------------------------------------------

it('signs a browser out with 204 and its cookie then answers 401', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $stale = $browser->copy();

    $browser->json('DELETE', '/api/v1/auth/token')->assertNoContent();

    assertErrorShape($stale->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('keeps the user\'s other browser and tokens signed in after one browser signs out', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $first = signedInBrowser($user);
    $second = signedInBrowser($user);

    $first->json('DELETE', '/api/v1/auth/token')->assertNoContent();

    $second->get('/api/v1/me')->assertOk();
    tokenCall($user, 'GET', '/api/v1/me', $token)->assertOk();
});

it('refuses a browser sign-out without the CSRF token', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);

    assertErrorShape($browser->copy()->withoutCsrfToken()->json('DELETE', '/api/v1/auth/token'), 419, 'PAGE_EXPIRED');
    $browser->get('/api/v1/me')->assertOk();
});

// --- Sign out everywhere --------------------------------------------------------------------------

it('adds users.session_version, 0 for an existing user', function () {
    $user = User::factory()->create();

    expect(DB::table('users')->where('id', $user->id)->value('session_version'))->toBe(0);
});

it('ends every browser session of the user when a token client signs out everywhere', function () {
    $user = User::factory()->create();
    $first = signedInBrowser($user);
    $second = signedInBrowser($user);

    tokenCall($user, 'POST', '/api/v1/auth/tokens/revoke-all')->assertNoContent();

    expect(DB::table('users')->where('id', $user->id)->value('session_version'))->toBe(1);
    assertErrorShape($first->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
    assertErrorShape($second->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('ends the user\'s tokens, devices and own session when a browser signs out everywhere', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    tokenCall($user, 'POST', '/api/v1/me/devices', $token, ['fcm_token' => 'fcm-token-phone', 'platform' => 'android'])->assertCreated();
    $browser = signedInBrowser($user);
    $other = signedInBrowser($user);
    $stale = $browser->copy();

    $browser->json('POST', '/api/v1/auth/tokens/revoke-all')->assertNoContent();

    assertErrorShape(tokenCall($user, 'GET', '/api/v1/me', $token), 401, 'UNAUTHENTICATED');
    expect(Device::query()->where('user_id', $user->id)->count())->toBe(0);
    assertErrorShape($stale->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
    assertErrorShape($other->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('does not end another user\'s sessions on sign out everywhere', function () {
    $user = User::factory()->create();
    $neighbour = User::factory()->create();
    $theirs = signedInBrowser($neighbour);

    tokenCall($user, 'POST', '/api/v1/auth/tokens/revoke-all')->assertNoContent();

    $theirs->get('/api/v1/me')->assertOk();
});

it('lets the user sign in again on a browser after signing out everywhere', function () {
    $user = User::factory()->create();
    signedInBrowser($user);
    tokenCall($user, 'POST', '/api/v1/auth/tokens/revoke-all')->assertNoContent();

    $fresh = signedInBrowser($user);

    $fresh->get('/api/v1/me')->assertOk();
});

// --- Closed and suspended ---------------------------------------------------------------------------

it('refuses a closed account on its session with 403 ACCOUNT_CLOSED once, then 401', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $user->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape($browser->get('/api/v1/me'), 403, 'ACCOUNT_CLOSED');
    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('lets a suspended user read on a session and refuses writes with 403 ACCOUNT_SUSPENDED', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $user->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Under review'])->save();

    $browser->get('/api/v1/me')->assertOk();
    assertErrorShape($browser->json('POST', '/api/v1/tasks', []), 403, 'ACCOUNT_SUSPENDED');
});

it('refuses push device registration on a session with 403 WEB_PUSH_NOT_AVAILABLE', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);

    assertErrorShape($browser->json('POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-token-browser', 'platform' => 'android']), 403, 'WEB_PUSH_NOT_AVAILABLE');

    expect(Device::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('leaves a token\'s push device linked to its token when a session sends the same FCM token', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    tokenCall($user, 'POST', '/api/v1/me/devices', $token, ['fcm_token' => 'fcm-token-shared', 'platform' => 'android'])->assertCreated();
    $tokenId = Device::query()->where('fcm_token', 'fcm-token-shared')->sole()->personal_access_token_id;
    $browser = signedInBrowser($user);

    assertErrorShape($browser->json('POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-token-shared', 'platform' => 'android']), 403, 'WEB_PUSH_NOT_AVAILABLE');

    expect($tokenId)->not->toBeNull()
        ->and(Device::query()->where('fcm_token', 'fcm-token-shared')->sole()->personal_access_token_id)->toBe($tokenId);
});

// --- TransientToken paths (risk D4) ------------------------------------------------------------

it('TransientToken: refuses a closed account with 403 ACCOUNT_CLOSED, not 500', function () {
    $user = User::factory()->create();
    $user->forceFill(['status' => UserStatus::Closed])->save();
    $this->actingAs($user, 'web');

    assertErrorShape($this->getJson('/api/v1/me'), 403, 'ACCOUNT_CLOSED');
});

it('TransientToken: signs out with 204, not 500', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'web');

    $this->deleteJson('/api/v1/auth/token')->assertNoContent();
});

it('TransientToken: refuses device registration with 403 WEB_PUSH_NOT_AVAILABLE, not 500', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'web');

    assertErrorShape($this->postJson('/api/v1/me/devices', ['fcm_token' => 'fcm-token-transient', 'platform' => 'android']), 403, 'WEB_PUSH_NOT_AVAILABLE');

    expect(Device::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('TransientToken: signs out everywhere with 204 and bumps session_version', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'web');

    $this->postJson('/api/v1/auth/tokens/revoke-all')->assertNoContent();

    expect(DB::table('users')->where('id', $user->id)->value('session_version'))->toBe(1);
});

it('has no unguarded currentAccessToken() call left in the app', function () {
    $calls = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        foreach (file($file->getPathname()) as $number => $line) {
            if (preg_match('/currentAccessToken\(\)\s*->\s*(delete|getKey)\(/', $line)) {
                $calls[] = str_replace(base_path().'/', '', $file->getPathname()).':'.($number + 1);
            }
        }
    }

    expect($calls)->toBe([]);
});

// --- Admin and app sessions never cross ------------------------------------------------------------

it('refuses the console session on the API after a real admin sign-in with 2FA', function () {
    $staff = AdminFixtures::staff('admin');
    $console = new Browser(origin: null);
    $console->adopt(AdminFixtures::signIn($staff)->assertRedirect());
    $console->form('GET', '/admin')->assertOk();

    $console->origin = Browser::APP_ORIGIN;

    assertErrorShape($console->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
    expect($console->cookie((string) config('session.cookie')))->not->toBeNull();
});

it('refuses a staff member signed in on the admin guard on the API', function () {
    $staff = AdminFixtures::staff('admin');
    $this->actingAs($staff, 'admin');

    assertErrorShape($this->getJson('/api/v1/me', ['Origin' => Browser::APP_ORIGIN]), 401, 'UNAUTHENTICATED');
});

it('sends the app session cookie on the console to the admin sign-in page', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    expect($browser->sessionId())->not->toBeNull();

    $browser->origin = null;

    $browser->form('GET', '/admin')->assertRedirect(route('admin.login'));
});

it('keeps the console signed in while the same staff member\'s phone signs in to the app', function () {
    $staff = AdminFixtures::staff('admin');
    $user = User::factory()->create();
    $console = new Browser(origin: null);
    $console->adopt(AdminFixtures::signIn($staff)->assertRedirect());
    $console->form('GET', '/admin')->assertOk();

    signedInBrowser($user)->get('/api/v1/me')->assertOk();

    $console->form('GET', '/admin')->assertOk();
    expect($console->cookieNames())->not->toContain(Browser::APP_COOKIE);
});

// --- Idle --------------------------------------------------------------------------------------------

it('keeps the app session for 30 days of idleness', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);

    $this->travel(29)->days();
    $browser->get('/api/v1/me')->assertOk();

    $this->travel(29)->days();
    $browser->get('/api/v1/me')->assertOk();
});

it('ends the app session after 30 days and a minute idle', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $browser->get('/api/v1/me')->assertOk();

    $this->travel(30 * 24 * 60 + 1)->minutes();

    assertErrorShape($browser->get('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

// --- Limiters key by user ------------------------------------------------------------------------------

it('shares a user\'s limiter budget between their session and their token', function () {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);

    foreach (range(1, 9) as $i) {
        tokenCall($user, 'DELETE', '/api/v1/auth/token', AuthFixtures::token($user))->assertNoContent();
    }

    $browser->json('DELETE', '/api/v1/auth/token')->assertNoContent();
    $browser->csrf()->assertOk();
    $browser->signIn($user)->assertOk();

    AuthFixtures::assertThrottled($browser->json('DELETE', '/api/v1/auth/token'));
});
