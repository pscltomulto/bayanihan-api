<?php

use App\Enums\Tier;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 10 (decision 0003 #4, D11): an account idle for 90 days or more
| that holds points or is tier 2 must re-verify its ID before its first
| cash-out.
|
| Contract assumed:
|   TouchLastActive, the only writer of last_active_at, stamps users.reverify_required_at = now
|   on the first authenticated request whose previous last_active_at is ≥ 90 days old, when the
|   user is tier 2 or holds points (available + locked + pending_cash_out > 0). The stamp is
|   never moved by later requests. GET /me gains reverify_required (bool).
|   POST /me/verification accepts a tier 2 user while the stamp is set; an approval of a
|   verification submitted after the stamp clears it (tier stays 2); a rejection leaves it.
|   Cash-out → 403 REVERIFY_REQUIRED while stamped; cash-in and tasks are unaffected.
|   Console ID queue rows gain reverification (bool).
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store', 'wallet.cash-ins.store');
    Storage::fake('private');
    Queue::fake();
});

function reverifyPing(User $user): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk();
}

function idleFor(User $user, int $days, int $extraSeconds = 0): User
{
    $user->forceFill(['last_active_at' => now()->subDays($days)->subSeconds($extraSeconds)])->save();

    return $user->fresh();
}

function reverifySubmit(User $user): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/verification', [
        'id_type' => 'philsys',
        'id_image' => UploadedFile::fake()->image('id.jpg', 1200, 800),
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 800, 800),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ], ['Accept' => 'application/json']);
}

it('does not stamp a tier 2 user idle for 89 days', function () {
    $this->freezeSecond();
    [$user] = PF::tierTwoWithAccount(500);
    idleFor($user, 89, 86399);

    reverifyPing($user)->assertJsonPath('data.reverify_required', false);

    expect($user->fresh()->reverify_required_at)->toBeNull();
});

it('stamps a tier 2 user idle for 90 days on their first request', function () {
    $this->freezeSecond();
    [$user] = PF::tierTwoWithAccount();
    idleFor($user, 90);

    reverifyPing($user)->assertJsonPath('data.reverify_required', true);

    expect($user->fresh()->reverify_required_at?->equalTo(now()))->toBeTrue();
});

it('does not stamp an idle tier 1 user with no points', function () {
    $user = idleFor(PF::tierOne(), 120);

    reverifyPing($user);

    expect($user->fresh()->reverify_required_at)->toBeNull();
});

it('stamps an idle tier 1 user holding points in any bucket (:dataset)', function (Closure $points) {
    $user = $points();
    idleFor($user, 90);

    reverifyPing($user);

    expect($user->fresh()->reverify_required_at)->not->toBeNull();
})->with([
    'available' => [fn () => PF::tierOne(50)],
    'locked only' => [function () {
        $user = PF::tierOne(300);
        WF::service()->lockForTask(WF::task($user, 300));

        return $user->fresh();
    }],
]);

it('stamps once: later requests never move the stamp', function () {
    [$user] = PF::tierTwoWithAccount();
    idleFor($user, 90);
    reverifyPing($user);
    $stamp = $user->fresh()->reverify_required_at;

    $this->travel(10)->minutes();
    reverifyPing($user);
    $this->travel(100)->days();
    reverifyPing($user);

    expect($user->fresh()->reverify_required_at->equalTo($stamp))->toBeTrue();
});

it('refuses a cash-out while stamped with 403 REVERIFY_REQUIRED', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    idleFor($user, 90);

    assertErrorShape(PF::cashOut($user, 1000, $account), 403, 'REVERIFY_REQUIRED');
    expect($user->fresh()->reverify_required_at)->not->toBeNull();
});

it('leaves cash-ins working while stamped, but pauses new posts until the ID is checked again (O8)', function () {
    [$user] = PF::tierTwoWithAccount(2000);
    idleFor($user, 90);
    reverifyPing($user);

    PF::cashIn($user, 500)->assertCreated();
    assertErrorShape(T::post($user, T::payload()), 409, 'ACCOUNT_REVIEW_PENDING');
});

it('accepts an ID submission from a stamped tier 2 user', function () {
    [$user] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['reverify_required_at' => now()])->save();

    reverifySubmit($user)->assertCreated();

    expect(Verification::query()->where('user_id', $user->id)->sole()->status)->toBe(VerificationStatus::Pending);
});

it('still refuses a tier 2 user who is not stamped with 409 ALREADY_VERIFIED', function () {
    [$user] = PF::tierTwoWithAccount();

    assertErrorShape(reverifySubmit($user), 409, 'ALREADY_VERIFIED');
});

it('refuses a second submission while one is pending', function () {
    [$user] = PF::tierTwoWithAccount();
    $user->forceFill(['reverify_required_at' => now()])->save();
    reverifySubmit($user)->assertCreated();

    assertErrorShape(reverifySubmit($user), 409, 'VERIFICATION_PENDING');
});

it('clears the stamp on approval, keeps tier 2 and lets the cash-out through', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['reverify_required_at' => now()->subMinute()])->save();
    reverifySubmit($user)->assertCreated();

    app(VerificationService::class)->approve(Verification::query()->where('user_id', $user->id)->sole(), AF::staff('admin'), (string) $user->legal_name, $user->birth_date->format('Y-m-d'));

    $user = $user->fresh();
    expect($user->reverify_required_at)->toBeNull()
        ->and($user->tier)->toBe(Tier::IdVerified);
    PF::cashOut($user, 1000, $account)->assertCreated();
});

it('keeps the stamp on rejection and keeps refusing the cash-out', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['reverify_required_at' => now()->subMinute()])->save();
    reverifySubmit($user)->assertCreated();

    app(VerificationService::class)->reject(Verification::query()->where('user_id', $user->id)->sole(), AF::staff('admin'), VerificationRejectReason::Blurry);

    expect($user->fresh()->reverify_required_at)->not->toBeNull()
        ->and($user->fresh()->tier)->toBe(Tier::IdVerified);
    assertErrorShape(PF::cashOut($user->fresh(), 1000, $account), 403, 'REVERIFY_REQUIRED');
});

it('does not clear the stamp with an approval of a verification submitted before it', function () {
    [$user] = PF::tierTwoWithAccount(2000);
    $old = Verification::factory()->for($user)->create(['created_at' => now()->subDays(100)]);
    $user->forceFill(['reverify_required_at' => now()])->save();

    app(VerificationService::class)->approve($old, AF::staff('admin'), (string) $user->legal_name, '1994-03-15');

    expect($user->fresh()->reverify_required_at)->not->toBeNull();
});

it('sends reverify_required false to a user who was never stamped', function () {
    reverifyPing(PF::tierOne())->assertJsonPath('data.reverify_required', false);
});

it('marks a re-verification in the console ID queue', function () {
    [$user] = PF::tierTwoWithAccount();
    $user->forceFill(['reverify_required_at' => now()->subMinute()])->save();
    reverifySubmit($user)->assertCreated();
    $first = User::factory()->tier1()->create();
    Verification::factory()->for($first)->create();

    $rows = collect(AF::listOf(AF::props(AF::get(AF::staff('moderator'), '/admin/verifications')), 'verifications'));

    expect($rows->firstWhere('ulid', $user->ulid)['reverification'] ?? null)->toBeTrue()
        ->and($rows->firstWhere('ulid', $first->ulid)['reverification'] ?? null)->toBeFalse();
});

it('approves a stamped tier 1 user\'s first ID check without comparing identity, and clears the stamp', function () {
    $user = idleFor(PF::tierOne(500), 90);
    reverifyPing($user)->assertJsonPath('data.reverify_required', true);
    reverifySubmit($user)->assertCreated();
    $verification = $user->verifications()->sole();

    $response = AF::post(AF::staff('admin'), "/admin/verifications/{$user->ulid}/approve", [
        'verification_id' => $verification->id, 'legal_name' => 'Juan Dela Cruz', 'birth_date' => '1990-01-01',
    ]);

    $response->assertSessionMissing('flash.error');
    $user = $user->fresh();
    expect($verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($user->tier)->toBe(Tier::IdVerified)
        ->and($user->legal_name)->toBe('Juan Dela Cruz')
        ->and($user->reverify_required_at)->toBeNull();
    reverifyPing($user)->assertJsonPath('data.reverify_required', false);
});
