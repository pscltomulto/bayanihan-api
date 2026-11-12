<?php

use App\Enums\CashOutStatus;
use App\Models\PayoutAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 5 (Q9, Q13, D3, D4, D14): payout accounts.
|
| Contract assumed (plan "Request / response shapes"):
|   GET    /wallet/payout-accounts          api.v1.wallet.payout-accounts.index   → {data: [account, …]} (own, live)
|   POST   /wallet/payout-accounts          api.v1.wallet.payout-accounts.store   {channel, account_number} → 201
|   PATCH  /wallet/payout-accounts/{ulid}   api.v1.wallet.payout-accounts.update  {is_default: true} → 200
|   DELETE /wallet/payout-accounts/{ulid}   api.v1.wallet.payout-accounts.destroy → 204 (soft delete)
|   account = {ulid, channel, account_number_masked ("•••• 4567"), is_default, usable_from, created_at}
|   usable_from = created_at + timers.payout_account_cooldown_hours. The name is always
|   users.legal_name, set by the server; anything the client sends as a name is ignored.
|   Number: ^09\d{9}$. Duplicate = same channel and number among the user's live accounts.
|   Another user's or an unknown ulid → 404. Throttle payout-accounts: 10 writes per day.
*/

beforeEach(fn () => PF::boot('wallet.payout-accounts.index', 'wallet.payout-accounts.store', 'wallet.payout-accounts.update', 'wallet.payout-accounts.destroy'));

const PAYOUT_ACCOUNT_KEYS = ['ulid', 'channel', 'account_number_masked', 'is_default', 'usable_from', 'created_at'];

it('adds a first account as the default, in the verified legal name, masked on the way out', function () {
    $this->freezeSecond();
    $user = PF::tierTwo();

    $response = PF::addAccount($user, '09171234567', 'maya')->assertCreated();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(PAYOUT_ACCOUNT_KEYS)
        ->and($response->json('data'))->toMatchArray([
            'channel' => 'maya',
            'account_number_masked' => '•••• 4567',
            'is_default' => true,
            'usable_from' => now()->addHours(24)->utc()->toIso8601ZuluString(),
            'created_at' => now()->utc()->toIso8601ZuluString(),
        ]);

    $account = PayoutAccount::query()->where('ulid', $response->json('data.ulid'))->sole();
    expect($account->user_id)->toBe($user->id)
        ->and($account->account_number)->toBe('09171234567')
        ->and($account->account_name)->toBe($user->legal_name)
        ->and($account->is_default)->toBeTrue();
});

it('adds a second account as not default', function () {
    $user = PF::tierTwo();
    PF::addAccount($user, '09171234567')->assertCreated();

    PF::addAccount($user, '09181234567', 'maya')->assertCreated()->assertJsonPath('data.is_default', false);

    expect(PayoutAccount::query()->where('user_id', $user->id)->where('is_default', true)->count())->toBe(1);
});

it('ignores a name sent by the client and stores the legal name', function () {
    $user = PF::tierTwo();

    PF::api($user, 'POST', '/api/v1/wallet/payout-accounts', ['channel' => 'gcash', 'account_number' => '09171234567', 'account_name' => 'Juan Dela Cruz'])->assertCreated();

    expect(PayoutAccount::query()->where('user_id', $user->id)->sole()->account_name)->toBe($user->legal_name);
});

it('reads the cooldown from timers.payout_account_cooldown_hours', function () {
    $this->freezeSecond();
    W::setSetting('timers', 'payout_account_cooldown_hours', 48);
    $user = PF::tierTwo();

    PF::addAccount($user)->assertCreated()->assertJsonPath('data.usable_from', now()->addHours(48)->utc()->toIso8601ZuluString());
});

it('tells the user an account was added, showing only its last 4 digits', function () {
    $user = PF::tierTwo();

    PF::addAccount($user, '09171234567')->assertCreated();

    $notices = A::notices($user, 'payout_account_added');
    expect($notices)->toHaveCount(1);
    $text = json_encode($notices[0]['data']);
    expect($text)->toContain('4567')
        ->not->toContain('0917123')
        ->not->toContain((string) $user->legal_name);
});

it('sends no notice when the account is refused', function () {
    $user = PF::tierOne();

    PF::addAccount($user)->assertForbidden();

    expect(A::noticeCount($user, 'payout_account_added'))->toBe(0);
});

it('refuses an account before ID verification (:dataset) with 403 TIER_TOO_LOW', function (int $tier) {
    $user = T::poster(0, $tier);

    assertErrorShape(PF::addAccount($user), 403, 'TIER_TOO_LOW');

    expect(PayoutAccount::query()->count())->toBe(0);
})->with(['tier 0' => [0], 'tier 1' => [1]]);

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    $user = PF::tierTwo();
    R::suspend($user);

    assertErrorShape(PF::addAccount($user), 403, 'ACCOUNT_SUSPENDED');
    expect(PayoutAccount::query()->count())->toBe(0);
});

it('refuses a fourth live account with 409 LIMIT_REACHED', function () {
    $user = PF::tierTwo();
    PF::addAccount($user, '09171234561')->assertCreated();
    PF::addAccount($user, '09171234562')->assertCreated();
    PF::addAccount($user, '09171234563')->assertCreated();

    $response = PF::addAccount($user, '09171234564');

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toMatchArray(['limit' => 'max_payout_accounts', 'max' => 3])
        ->and(PayoutAccount::query()->where('user_id', $user->id)->count())->toBe(3);
});

it('reads the account cap from limits.max_payout_accounts', function () {
    W::setSetting('limits', 'max_payout_accounts', 1);
    $user = PF::tierTwo();
    PF::addAccount($user, '09171234561')->assertCreated();

    assertErrorShape(PF::addAccount($user, '09171234562'), 409, 'LIMIT_REACHED');
});

it('does not count deleted accounts towards the cap', function () {
    $user = PF::tierTwo();
    foreach (['09171234561', '09171234562', '09171234563'] as $number) {
        PF::addAccount($user, $number)->assertCreated();
    }
    PF::removeAccount($user, PayoutAccount::query()->where('account_number', '09171234563')->sole())->assertNoContent();

    PF::addAccount($user, '09171234564')->assertCreated();
});

it('refuses the same channel and number twice with 422 on account_number', function () {
    $user = PF::tierTwo();
    PF::addAccount($user, '09171234567', 'gcash')->assertCreated();

    AuthFixtures::assertValidationError(PF::addAccount($user, '09171234567', 'gcash'), 'account_number');
    expect(PayoutAccount::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('accepts the same number on the other channel, and again after the first was deleted', function () {
    $user = PF::tierTwo();
    $first = PF::addAccount($user, '09171234567', 'gcash')->assertCreated()->json('data.ulid');

    PF::addAccount($user, '09171234567', 'maya')->assertCreated();
    PF::removeAccount($user, $first)->assertNoContent();
    PF::addAccount($user, '09171234567', 'gcash')->assertCreated();
});

it('lets two users add the same number', function () {
    PF::addAccount(PF::tierTwo(), '09171234567')->assertCreated();
    PF::addAccount(PF::tierTwo(), '09171234567')->assertCreated();
});

it('refuses a number that is not 09 and 9 digits (:dataset)', function (mixed $number) {
    $user = PF::tierTwo();

    AuthFixtures::assertValidationError(PF::api($user, 'POST', '/api/v1/wallet/payout-accounts', ['channel' => 'gcash', 'account_number' => $number]), 'account_number');
})->with([
    'ten digits' => ['0917123456'],
    'twelve digits' => ['091712345678'],
    'E.164' => ['+639171234567'],
    'starts 08' => ['08171234567'],
    'dashes' => ['0917-123-4567'],
    'spaces' => ['0917 123 4567'],
    'an integer' => [9171234567],
    'missing' => [null],
]);

it('refuses an unknown channel with 422 on channel', function () {
    AuthFixtures::assertValidationError(PF::addAccount(PF::tierTwo(), '09171234567', 'bank'), 'channel');
});

it('lists only the user\'s live accounts, masked', function () {
    $user = PF::tierTwo();
    PF::account($user, '09171234561');
    $deleted = PF::account($user, '09171234562');
    $deleted->delete();
    PF::account(PF::tierTwo(), '09171234569');

    $data = PF::accounts($user)->assertOk()->json('data');

    expect($data)->toHaveCount(1)
        ->and(array_keys($data[0]))->toEqualCanonicalizing(PAYOUT_ACCOUNT_KEYS)
        ->and($data[0]['account_number_masked'])->toBe('•••• 4561');
});

it('lets a tier 1 user and a suspended user list their accounts', function () {
    $tierOne = PF::tierOne();
    PF::accounts($tierOne)->assertOk()->assertJsonPath('data', []);

    $suspended = PF::tierTwo();
    PF::account($suspended);
    R::suspend($suspended);
    expect(PF::accounts($suspended)->assertOk()->json('data'))->toHaveCount(1);
});

it('makes another account the default and clears the old one in one step', function () {
    $user = PF::tierTwo();
    $old = PF::account($user, '09171234561');
    $new = PF::account($user, '09171234562');

    PF::makeDefault($user, $new)->assertOk()->assertJsonPath('data.is_default', true)->assertJsonPath('data.ulid', $new->ulid);

    expect($new->fresh()->is_default)->toBeTrue()
        ->and($old->fresh()->is_default)->toBeFalse();
});

it('keeps the default when it is made default again', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);

    PF::makeDefault($user, $account)->assertOk();

    expect($account->fresh()->is_default)->toBeTrue();
});

it('accepts only is_default true on PATCH (:dataset)', function (array $body, string $field) {
    $user = PF::tierTwo();
    $account = PF::account($user);

    AuthFixtures::assertValidationError(PF::api($user, 'PATCH', "/api/v1/wallet/payout-accounts/{$account->ulid}", $body), $field);
    expect($account->fresh()->is_default)->toBeTrue();
})->with([
    'is_default false' => [['is_default' => false], 'is_default'],
    'missing' => [[], 'is_default'],
    'a string' => [['is_default' => 'yes'], 'is_default'],
]);

it('ignores a new number sent on PATCH: editing a number is delete and add (Q9)', function () {
    $user = PF::tierTwo();
    $account = PF::account($user, '09171234567');

    PF::api($user, 'PATCH', "/api/v1/wallet/payout-accounts/{$account->ulid}", ['is_default' => true, 'account_number' => '09189999999']);

    expect($account->fresh()->account_number)->toBe('09171234567');
});

it('soft-deletes an account with 204', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);

    PF::removeAccount($user, $account)->assertNoContent();

    expect(PayoutAccount::withTrashed()->find($account->id)->trashed())->toBeTrue();
});

it('promotes the newest remaining account when the default is deleted', function () {
    $user = PF::tierTwo();
    $default = PF::account($user, '09171234561', hoursAgo: 72);
    $older = PF::account($user, '09171234562', hoursAgo: 60);
    $newest = PF::account($user, '09171234563', hoursAgo: 30);

    PF::removeAccount($user, $default)->assertNoContent();

    expect($newest->fresh()->is_default)->toBeTrue()
        ->and($older->fresh()->is_default)->toBeFalse();
});

it('leaves no default when the last account is deleted', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);

    PF::removeAccount($user, $account)->assertNoContent();

    expect(PayoutAccount::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('keeps the snapshot of a cash-out in flight when its account is deleted (:dataset)', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000);

    PF::removeAccount($user, $account)->assertNoContent();

    $cashOut = $cashOut->fresh();
    expect($cashOut->account_number)->toBe(PF::NUMBER)
        ->and($cashOut->account_name)->toBe($user->legal_name)
        ->and($cashOut->payout_account_id)->toBe($account->id)
        ->and($cashOut->status)->toBe($status);
})->with(fn () => [CashOutStatus::Requested, CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed]);

it('answers 404 for another user\'s or an unknown account (:dataset)', function (string $method) {
    $owner = PF::tierTwo();
    $account = PF::account($owner);
    $intruder = PF::tierTwo();
    PF::account($intruder, '09181234567');

    foreach ([$account->ulid, '01JCC4K8P0R2T4V6X8Z0B2D4F6'] as $ulid) {
        $response = $method === 'PATCH' ? PF::makeDefault($intruder, $ulid) : PF::removeAccount($intruder, $ulid);
        assertErrorShape($response, 404, 'NOT_FOUND');
    }

    expect($account->fresh()->is_default)->toBeTrue()
        ->and($account->fresh()->trashed())->toBeFalse();
})->with(['PATCH', 'DELETE']);

it('answers 404 for a deleted account', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);
    $account->delete();

    assertErrorShape(PF::makeDefault($user, $account), 404, 'NOT_FOUND');
});

it('refuses changes from a suspended user with 403 ACCOUNT_SUSPENDED (:dataset)', function (string $method) {
    $user = PF::tierTwo();
    $account = PF::account($user);
    R::suspend($user);

    assertErrorShape($method === 'PATCH' ? PF::makeDefault($user, $account) : PF::removeAccount($user, $account), 403, 'ACCOUNT_SUSPENDED');
})->with(['PATCH', 'DELETE']);

it('never sends a full account number, the account name or the legal name', function () {
    $user = PF::tierTwo();
    $store = PF::addAccount($user, '09171234567');
    $second = PF::addAccount($user, '09181234567', 'maya');

    foreach ([$store, $second, PF::accounts($user), PF::makeDefault($user, $second->json('data.ulid'))] as $response) {
        PF::assertPrivate($response, ['09171234567', '09181234567', '0917123456', (string) $user->legal_name]);
    }
});

it('throttles account writes to 10 a day per user', function () {
    $user = PF::tierTwo();
    $account = PF::account($user);

    foreach (range(1, 10) as $i) {
        PF::makeDefault($user, $account)->assertOk();
    }

    AuthFixtures::assertThrottled(PF::makeDefault($user, $account));
    PF::accounts($user)->assertOk();
});

it('needs a token', function () {
    assertErrorShape($this->getJson('/api/v1/wallet/payout-accounts'), 401, 'UNAUTHENTICATED');
    assertErrorShape($this->postJson('/api/v1/wallet/payout-accounts', ['channel' => 'gcash', 'account_number' => PF::NUMBER]), 401, 'UNAUTHENTICATED');
});

it('stores the account created_at in UTC and masks with the last 4 digits only', function () {
    $user = PF::tierTwo();

    $data = PF::addAccount($user, '09170000042')->json('data');

    expect($data['account_number_masked'])->toBe('•••• 0042')
        ->and(Carbon::parse($data['created_at'])->utcOffset())->toBe(0)
        ->and(DB::table('payout_accounts')->where('ulid', $data['ulid'])->value('account_number'))->toBe('09170000042');
});
