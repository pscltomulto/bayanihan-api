<?php

use App\Enums\Tier;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\IdentityMismatch;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;

/*
| Fix round 1, owner decision O5: a re-verification (a check sent after
| reverify_required_at) is approved only when the legal name and birth date
| entered match the stored ones (name trimmed, spaces collapsed, any case);
| otherwise 409 IDENTITY_MISMATCH, nothing written, the stamp stays. The
| review page shows the stored identity for a re-verification only, and the
| view is logged. No payout account can be added while the stamp is set.
*/

beforeEach(function () {
    PF::boot('wallet.payout-accounts.store');
    Storage::fake('private');
    Queue::fake();
});

/**
 * @return array{0: User, 1: Verification}
 */
function reverifying(): array
{
    [$user] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15', 'reverify_required_at' => now()->subHour()])->save();
    $verification = Verification::factory()->for($user)->create(['created_at' => now()->subMinutes(30)]);

    return [$user->fresh(), $verification];
}

it('refuses a re-verification whose :dataset differs with 409 IDENTITY_MISMATCH and writes nothing', function (string $name, string $birth) {
    [$user, $verification] = reverifying();
    $before = AF::state();

    expect(fn () => app(VerificationService::class)->approve($verification, AF::staff('admin'), $name, $birth))
        ->toThrow(IdentityMismatch::class);

    $user = $user->fresh();
    expect(AF::state())->toBe($before)
        ->and($verification->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and($user->reverify_required_at)->not->toBeNull()
        ->and($user->legal_name)->toBe('Rosa Maria Dumaguete')
        ->and($user->birth_date->format('Y-m-d'))->toBe('1994-03-15');
})->with([
    'legal name' => ['Rosa Maria Santos', '1994-03-15'],
    'birth date' => ['Rosa Maria Dumaguete', '1994-03-16'],
]);

it('answers IDENTITY_MISMATCH as a 409 domain error', function () {
    $e = new IdentityMismatch;

    expect($e->status())->toBe(409)
        ->and($e->errorCode())->toBe('IDENTITY_MISMATCH');
});

it('sends the console back with flash error IDENTITY_MISMATCH and keeps the cash-out refused', function () {
    [$user, $verification] = reverifying();

    $response = AF::post(AF::staff('admin'), "/admin/verifications/{$user->ulid}/approve", [
        'verification_id' => $verification->id, 'legal_name' => 'Juan Dela Cruz', 'birth_date' => '1994-03-15',
    ]);

    AF::assertFlashError($response, 'IDENTITY_MISMATCH');
    assertErrorShape(PF::cashOut($user->fresh(), 1000, $user->payoutAccounts()->firstOrFail()), 403, 'REVERIFY_REQUIRED');
});

it('approves a re-verification whose name differs only in case and spaces, and clears the stamp', function () {
    [$user, $verification] = reverifying();

    app(VerificationService::class)->approve($verification, AF::staff('admin'), '  rosa   MARIA dumaguete ', '1994-03-15');

    $user = $user->fresh();
    expect($verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($user->reverify_required_at)->toBeNull()
        ->and($user->tier)->toBe(Tier::IdVerified);
});

it('approves a first ID check with any name and birth date', function () {
    $user = PF::tierOne();
    $verification = Verification::factory()->for($user)->create();

    app(VerificationService::class)->approve($verification, AF::staff('admin'), 'Juan Dela Cruz', '1990-01-01');

    expect($verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($user->fresh()->legal_name)->toBe('Juan Dela Cruz');
});

it('does not compare identity for an older check approved while stamped', function () {
    [$user] = reverifying();
    $old = Verification::query()->where('user_id', $user->id)->sole();
    $old->forceFill(['created_at' => now()->subDays(100)])->save();

    app(VerificationService::class)->approve($old->fresh(), AF::staff('admin'), 'Juan Dela Cruz', '1990-01-01');

    expect($old->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($user->fresh()->reverify_required_at)->not->toBeNull();
});

it('shows the stored legal name and birth date on a re-verification review and logs the view', function () {
    [$user, $verification] = reverifying();
    $staff = AF::staff('moderator');

    $props = AF::props(AF::get($staff, "/admin/verifications/{$user->ulid}"));

    expect($props['stored_identity'])->toBe(['legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15']);
    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(1)
        ->and($logs->first()->subject_id)->toBe($verification->id)
        ->and($logs->first()->reason)->toContain('stored legal name');
});

it('shows no stored identity on a first ID check review', function () {
    $user = PF::tierOne();
    Verification::factory()->for($user)->create();

    $props = AF::props(AF::get(AF::staff('moderator'), "/admin/verifications/{$user->ulid}"));

    expect($props['stored_identity'])->toBeNull()
        ->and(AF::logs('sensitive_view')->first()->reason)->not->toContain('stored legal name');
});

it('shows no stored identity to staff reviewing their own linked account', function () {
    [$user] = reverifying();

    $props = AF::props(AF::get(AF::staff('admin', linked: $user), "/admin/verifications/{$user->ulid}"));

    expect($props['stored_identity'])->toBeNull()
        ->and(AF::sensitiveViews())->toBe(0);
});

it('refuses to add a payout account while re-verification is pending with 403 REVERIFY_REQUIRED', function () {
    [$user] = reverifying();
    $before = PF::accounts($user)->json('data');

    assertErrorShape(PF::addAccount($user, '09187654321'), 403, 'REVERIFY_REQUIRED');

    expect(PF::accounts($user)->json('data'))->toBe($before);
});

it('shows no stored identity once the latest re-verification is :dataset', function (VerificationStatus $status) {
    [$user, $verification] = reverifying();
    $verification->forceFill(['status' => $status, 'reviewed_at' => now()])->save();

    $props = AF::props(AF::get(AF::staff('moderator'), "/admin/verifications/{$user->ulid}"));

    expect($props['stored_identity'])->toBeNull()
        ->and(AF::logs('sensitive_view')->first()->reason)->not->toContain('stored legal name');
})->with([
    'approved' => [VerificationStatus::Approved],
    'rejected' => [VerificationStatus::Rejected],
]);

it('shows no stored identity on a stamped user\'s first ID check, which has none', function () {
    $user = PF::tierOne(500);
    $user->forceFill(['reverify_required_at' => now()->subHour()])->save();
    Verification::factory()->for($user)->create(['created_at' => now()->subMinutes(30)]);

    $props = AF::props(AF::get(AF::staff('moderator'), "/admin/verifications/{$user->ulid}"));

    expect($props['stored_identity'])->toBeNull()
        ->and(AF::logs('sensitive_view')->first()->reason)->not->toContain('stored legal name');
});

it('compares a re-verification of a user with an approved check on file even when no legal name is stored', function () {
    $user = PF::tierOne(500);
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Approved, 'reviewed_at' => now()->subYear(), 'revoked_at' => now()->subMonths(6), 'created_at' => now()->subYear()]);
    $user->forceFill(['legal_name' => null, 'birth_date' => null, 'reverify_required_at' => now()->subHour()])->save();
    $verification = Verification::factory()->for($user)->create(['created_at' => now()->subMinutes(30)]);

    expect(VerificationService::comparesIdentity($verification, $user->fresh()))->toBeTrue()
        ->and(fn () => app(VerificationService::class)->approve($verification, AF::staff('admin'), 'Juan Dela Cruz', '1990-01-01'))
        ->toThrow(IdentityMismatch::class);
    expect($verification->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and($user->fresh()->reverify_required_at)->not->toBeNull();
});
