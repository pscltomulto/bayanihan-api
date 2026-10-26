<?php

use App\Enums\UserStatus;
use App\Jobs\PruneIdleTokens;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Notifications\NewSignIn;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function callMe(string $token, string $method = 'GET', string $uri = '/api/v1/me')
{
    app('auth')->forgetGuards();

    return test()->json($method, $uri, [], ['Authorization' => 'Bearer '.$token]);
}

function signInByOtp(string $phone, array $extra = [])
{
    test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);

    return test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => test()->otp->lastCodeFor($phone)] + $extra)->assertOk();
}

// --- last_used_at ------------------------------------------------------------------

it('stores last_used_at at most once a minute', function () {
    $this->freezeSecond();
    $token = AuthFixtures::token(User::factory()->create());
    callMe($token)->assertOk();
    $first = now()->copy();

    $this->travel(30)->seconds();
    callMe($token)->assertOk();
    expect(PersonalAccessToken::query()->sole()->last_used_at->equalTo($first))->toBeTrue();

    $this->travel(31)->seconds();
    callMe($token)->assertOk();
    expect(PersonalAccessToken::query()->sole()->last_used_at->equalTo(now()))->toBeTrue();
});

it('stores the first use of a new token', function () {
    $this->freezeSecond();
    $token = AuthFixtures::token(User::factory()->create());

    callMe($token)->assertOk();

    expect(PersonalAccessToken::query()->sole()->last_used_at?->equalTo(now()))->toBeTrue();
});

// --- Revoke all ---------------------------------------------------------------------

it('signs out every device, including the current one, with 204', function () {
    $user = User::factory()->create();
    $phone = AuthFixtures::token($user, 'phone');
    $tablet = AuthFixtures::token($user, 'tablet');
    $other = AuthFixtures::token(User::factory()->create());

    callMe($phone, 'POST', '/api/v1/auth/tokens/revoke-all')->assertNoContent();

    expect($user->tokens()->count())->toBe(0)
        ->and(PersonalAccessToken::query()->count())->toBe(1);
    assertErrorShape(callMe($phone), 401, 'UNAUTHENTICATED');
    assertErrorShape(callMe($tablet), 401, 'UNAUTHENTICATED');
    callMe($other)->assertOk();
});

it('names the revoke-all route and requires a token', function () {
    expect(route('api.v1.auth.tokens.revoke-all', absolute: false))->toBe('/api/v1/auth/tokens/revoke-all');

    assertErrorShape($this->postJson('/api/v1/auth/tokens/revoke-all'), 401, 'UNAUTHENTICATED');
});

// --- Token cap ----------------------------------------------------------------------

it('keeps at most 10 tokens, deleting the one used least recently', function () {
    $user = User::factory()->create(['phone' => '+639171234567']);
    foreach (range(1, 10) as $i) {
        $user->createToken("old-{$i}")->accessToken->forceFill(['last_used_at' => now()->subDays(20 - $i)])->save();
    }

    signInByOtp('+639171234567', ['device_name' => 'newest']);

    expect($user->tokens()->count())->toBe(10)
        ->and($user->tokens()->where('name', 'old-1')->exists())->toBeFalse()
        ->and($user->tokens()->where('name', 'newest')->exists())->toBeTrue();
});

// --- New sign-in notice -------------------------------------------------------------

it('notifies an existing user of a new sign-in, naming only the token', function () {
    $user = User::factory()->create(['phone' => '+639171234567']);

    signInByOtp('+639171234567', ['device_name' => 'Redmi Note 12']);

    $row = DB::table('notifications')->sole();
    $data = json_decode($row->data, true);
    expect($row->type)->toBe('new_sign_in')
        ->and($row->notifiable_type)->toBe('user')
        ->and((int) $row->notifiable_id)->toBe($user->id)
        ->and(array_keys($data))->toEqualCanonicalizing(['kind', 'title', 'body'])
        ->and($data['kind'])->toBe('new_sign_in')
        ->and($data['body'])->toContain('Redmi Note 12')
        ->and($row->data)->not->toContain('127.0.0.1')
        ->and($row->data)->not->toContain('device-');
});

it('sends no sign-in notice to a new user', function () {
    signInByOtp('+639171234567');

    expect(DB::table('notifications')->count())->toBe(0);
});

// --- Idle token pruning ---------------------------------------------------------------

it('prunes tokens idle longer than token_idle_days', function () {
    $user = User::factory()->create();
    $user->createToken('idle')->accessToken->forceFill(['last_used_at' => now()->subDays(91)])->save();
    $user->createToken('recent')->accessToken->forceFill(['last_used_at' => now()->subDays(89)])->save();
    $never = $user->createToken('never-used')->accessToken;
    $never->forceFill(['created_at' => now()->subDays(91)])->save();
    $user->createToken('new-never-used');

    (new PruneIdleTokens)->handle();

    expect($user->tokens()->pluck('name')->sort()->values()->all())->toBe(['new-never-used', 'recent']);
});

it('schedules PruneIdleTokens daily', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === PruneIdleTokens::class);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});

// --- Closed accounts ------------------------------------------------------------------

it('refuses a closed account on any authenticated route and deletes the token', function (string $method, string $uri) {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $user->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape(callMe($token, $method, $uri), 403, 'ACCOUNT_CLOSED');

    expect(PersonalAccessToken::query()->count())->toBe(0);
    assertErrorShape(callMe($token), 401, 'UNAUTHENTICATED');
})->with([
    'GET /me' => ['GET', '/api/v1/me'],
    'GET /me/verification' => ['GET', '/api/v1/me/verification'],
    'POST /me/devices' => ['POST', '/api/v1/me/devices'],
    'DELETE /auth/token' => ['DELETE', '/api/v1/auth/token'],
]);

it('rejects the token of a soft-deleted user', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $user->delete();

    assertErrorShape(callMe($token), 401, 'UNAUTHENTICATED');
});

// --- Device names -------------------------------------------------------------------

it('keeps the sign-in notice text static and quotes the device name as a label', function () {
    User::factory()->create(['phone' => '+639171234567']);

    signInByOtp('+639171234567', ['device_name' => 'Redmi Note 12 (5G)']);

    $body = json_decode(DB::table('notifications')->sole()->data, true)['body'];
    expect($body)->toBe(NewSignIn::BODY.' Device: "Redmi Note 12 (5G)"');
});

it('accepts device names of letters, numbers, spaces and . _ ( ) -', function (string $name) {
    signInByOtp('+639171234567', ['device_name' => $name]);

    expect(PersonalAccessToken::query()->sole()->name)->toBe($name);
})->with(['Redmi Note 12', 'Galaxy A14 (5G)', 'vivo_Y16-2.0', 'Teléfono de María', str_repeat('a', 40)]);

it('rejects other device names', function (string $name) {
    $this->postJson(AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);

    AuthFixtures::assertValidationError($this->postJson(AuthFixtures::OTP_VERIFY, [
        'phone' => '+639171234567',
        'code' => $this->otp->lastCodeFor('+639171234567'),
        'device_name' => $name,
    ]), 'device_name');

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'too long' => str_repeat('a', 41),
    'quote' => 'Phone" onclick="x',
    'angle brackets' => '<script>',
    'newline' => "Redmi\nNote",
    'link' => 'https://evil.example',
    'emoji' => "Phone \u{1F600}",
]);
