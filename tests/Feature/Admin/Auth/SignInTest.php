<?php

use App\Models\AdminUser;
use Database\Seeders\OwnerAdminSeeder;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 2: password sign-in on the admin guard (Fortify, prefix admin),
| then the TOTP challenge. Every staff member must have confirmed 2FA before
| any page but setup and sign-out (Q3). Login and challenge are each limited
| to 5 attempts a minute (per email + address for the password), and the
| password to 20 an hour per email + address (owner, fix round 1 of 10b: a
| stranger's failures elsewhere never lock a staff member out).
*/

function loginWith(string $email, string $password): TestResponse
{
    app('auth')->forgetGuards();

    return test()->from(AF::LOGIN_URL)->post(AF::LOGIN_URL, ['email' => $email, 'password' => $password]);
}

function emailError(): ?string
{
    $errors = session('errors');

    // The json session serializer leaves the bag as a plain array once the response is sent.
    return is_array($errors) ? ($errors['default']['messages']['email'][0] ?? null) : $errors?->first('email');
}

it('signs in with the password, asks for the TOTP code, then opens the dashboard', function () {
    $staff = AF::staff('admin');

    $password = loginWith($staff->email, AF::PASSWORD);
    $password->assertRedirect('/admin/two-factor-challenge');
    expect(AF::signedInId())->toBeNull();

    AF::assertPage(AF::get(null, '/admin/two-factor-challenge'), 'Admin/Auth/TwoFactorChallenge');

    app('auth')->forgetGuards();
    $this->post('/admin/two-factor-challenge', ['code' => AF::totp($staff)])->assertRedirect('/admin');

    expect(AF::signedInId())->toBe($staff->id)
        ->and($staff->fresh()->last_login_at)->not->toBeNull();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
});

it('refuses a wrong password, an unknown email and an inactive staff member with the same message', function () {
    $staff = AF::staff('admin');
    $inactive = AF::staff('admin', active: false);

    loginWith($staff->email, 'not-the-password')->assertRedirect(AF::LOGIN_URL);
    $wrong = emailError();
    loginWith('nobody@bayanihan.test', AF::PASSWORD)->assertRedirect(AF::LOGIN_URL);
    $unknown = emailError();
    loginWith($inactive->email, AF::PASSWORD)->assertRedirect(AF::LOGIN_URL);
    $deactivated = emailError();

    expect($wrong)->toBeString()->not->toBe('')
        ->and($unknown)->toBe($wrong)
        ->and($deactivated)->toBe($wrong)
        ->and(AF::signedInId())->toBeNull()
        ->and(session('login.id'))->toBeNull()
        ->and($inactive->fresh()->last_login_at)->toBeNull();
});

it('does exactly one password hash check and no hashing for a known or an unknown email', function () {
    $staff = AF::staff('admin');
    $hasher = new class(app('hash')->driver()) implements Hasher
    {
        public int $makes = 0;

        public int $checks = 0;

        public function __construct(private readonly Hasher $inner) {}

        public function info($hashedValue)
        {
            return $this->inner->info($hashedValue);
        }

        public function make($value, array $options = [])
        {
            $this->makes++;

            return $this->inner->make($value, $options);
        }

        public function check($value, $hashedValue, array $options = [])
        {
            $this->checks++;

            return $this->inner->check($value, $hashedValue, $options);
        }

        public function needsRehash($hashedValue, array $options = [])
        {
            return $this->inner->needsRehash($hashedValue, $options);
        }
    };
    Hash::swap($hasher);

    $counts = function (string $email) use ($hasher): array {
        [$hasher->makes, $hasher->checks] = [0, 0];
        loginWith($email, 'not-the-password')->assertRedirect(AF::LOGIN_URL);

        return [$hasher->makes, $hasher->checks];
    };

    $counts('first-unknown@bayanihan.test');

    expect($counts('nobody@bayanihan.test'))->toBe([0, 1])
        ->and($counts($staff->email))->toBe([0, 1]);
});

it('never sends an inactive staff member to the 2FA challenge', function () {
    $inactive = AF::staff('owner', active: false);

    $response = loginWith($inactive->email, AF::PASSWORD);

    expect($response->headers->get('Location'))->not->toContain('two-factor-challenge');
    AF::assertRedirectsToLogin(AF::get(null, '/admin/two-factor-challenge'));
});

it('answers 429 to the sixth sign-in attempt in a minute for the same email', function () {
    $staff = AF::staff('admin');

    foreach (range(1, 5) as $attempt) {
        expect(loginWith($staff->email, 'wrong-'.$attempt)->status())->not->toBe(429, "attempt {$attempt}");
    }

    loginWith($staff->email, AF::PASSWORD)->assertStatus(429);
    expect(AF::signedInId())->toBeNull();
});

it('answers 429 to the 21st sign-in attempt in an hour for one email from one address', function () {
    $staff = AF::staff('admin');
    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

    foreach (range(1, 20) as $attempt) {
        expect(loginWith($staff->email, 'wrong-'.$attempt)->status())->not->toBe(429, "attempt {$attempt}");

        if ($attempt % 5 === 0) {
            test()->travel(61)->seconds();
        }
    }

    loginWith($staff->email, AF::PASSWORD)->assertStatus(429);
    expect(AF::signedInId())->toBeNull();

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    loginWith(AF::staff('admin')->email, AF::PASSWORD)->assertRedirect('/admin/two-factor-challenge');
});

it('keeps the hourly sign-in limit per email and address: 20 failures from one address do not lock the email out of another', function () {
    $staff = AF::staff('admin');
    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

    foreach (range(1, 20) as $attempt) {
        loginWith($staff->email, 'wrong-'.$attempt);

        if ($attempt % 5 === 0) {
            test()->travel(61)->seconds();
        }
    }

    loginWith($staff->email, 'wrong-21')->assertStatus(429);

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    loginWith($staff->email, AF::PASSWORD)->assertRedirect('/admin/two-factor-challenge');
});

it('keeps the per-minute sign-in limit per email and address', function () {
    $staff = AF::staff('admin');
    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

    foreach (range(1, 5) as $attempt) {
        loginWith($staff->email, 'wrong-'.$attempt);
    }

    loginWith($staff->email, AF::PASSWORD)->assertStatus(429);

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
    loginWith($staff->email, AF::PASSWORD)->assertRedirect('/admin/two-factor-challenge');
});

it('keeps the sign-in limit per email: another staff member can still sign in', function () {
    $staff = AF::staff('admin');
    $other = AF::staff('admin');

    foreach (range(1, 6) as $attempt) {
        loginWith($staff->email, 'wrong-'.$attempt);
    }

    loginWith($other->email, AF::PASSWORD)->assertRedirect('/admin/two-factor-challenge');
});

it('lets the seeded owner sign in, sends them to 2FA setup, and opens the dashboard once 2FA is confirmed', function () {
    config(['bayanihan.owner_admin' => ['name' => 'Ana Owner', 'email' => 'owner@bayanihan.test', 'password' => AF::PASSWORD]]);
    (new OwnerAdminSeeder)->run();

    loginWith('owner@bayanihan.test', AF::PASSWORD)->assertRedirect('/admin');
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
    AF::assertPage(AF::get(null, AF::SETUP_URL), 'Admin/Auth/TwoFactorSetup');

    $owner = AdminUser::query()->where('email', 'owner@bayanihan.test')->sole();
    AF::enableTwoFactor($owner);

    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
});
