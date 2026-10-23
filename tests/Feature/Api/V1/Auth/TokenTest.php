<?php

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

/**
 * Drop the guards' cached user so the next request authenticates from scratch,
 * as a real separate HTTP request would.
 */
function freshRequest(): void
{
    app('auth')->forgetGuards();
}

function getMe(string $token)
{
    freshRequest();

    return test()->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$token]);
}

it('uses the bayn_ token prefix and a 90 day idle expiry in config', function () {
    expect(config('sanctum.token_prefix'))->toBe('bayn_')
        ->and(config('bayanihan.token_idle_days'))->toBe(90);
});

it('issues a token on sign-in that works on GET /me', function () {
    $this->postJson(AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $token = $this->postJson(AuthFixtures::OTP_VERIFY, [
        'phone' => '+639171234567',
        'code' => $this->otp->lastCodeFor('+639171234567'),
    ])->assertOk()->json('data.token');

    getMe($token)->assertOk()->assertJsonPath('data.phone', '+639171234567');
});

it('rejects GET /me without a token', function () {
    assertErrorShape($this->getJson('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('rejects GET /me with an unknown token', function () {
    assertErrorShape(getMe('bayn_notarealtoken0000000000000000000000000000'), 401, 'UNAUTHENTICATED');
});

it('signs out with 204 and the token stops working', function () {
    $token = AuthFixtures::token(User::factory()->create());

    freshRequest();
    $this->deleteJson('/api/v1/auth/token', [], ['Authorization' => 'Bearer '.$token])->assertNoContent();

    assertErrorShape(getMe($token), 401, 'UNAUTHENTICATED');
});

it('signs out only the current token', function () {
    $user = User::factory()->create();
    $phone = AuthFixtures::token($user, 'phone');
    $tablet = AuthFixtures::token($user, 'tablet');

    freshRequest();
    $this->deleteJson('/api/v1/auth/token', [], ['Authorization' => 'Bearer '.$phone])->assertNoContent();

    expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['tablet']);
    getMe($tablet)->assertOk();
});

it('rejects sign-out without a token', function () {
    assertErrorShape($this->deleteJson('/api/v1/auth/token'), 401, 'UNAUTHENTICATED');
});

it('expires a token unused for 90 days and a minute', function () {
    $token = AuthFixtures::token(User::factory()->create());

    $this->travel(90)->days();
    $this->travel(1)->minutes();

    assertErrorShape(getMe($token), 401, 'UNAUTHENTICATED');
});

it('keeps a token valid just under 90 days after it was issued', function () {
    $token = AuthFixtures::token(User::factory()->create());

    $this->travel(89)->days();

    getMe($token)->assertOk();
});

it('rolls the expiry forward each time the token is used', function () {
    $token = AuthFixtures::token(User::factory()->create());

    $this->travel(60)->days();
    getMe($token)->assertOk();

    $this->travel(80)->days(); // day 140: 80 days after the last use
    getMe($token)->assertOk();
});

it('expires a token 90 days after its last use', function () {
    $token = AuthFixtures::token(User::factory()->create());

    $this->travel(60)->days();
    getMe($token)->assertOk();

    $this->travel(90)->days();
    $this->travel(1)->minutes();
    assertErrorShape(getMe($token), 401, 'UNAUTHENTICATED');
});
