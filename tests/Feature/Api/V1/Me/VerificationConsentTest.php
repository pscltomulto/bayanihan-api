<?php

use App\Enums\ConsentKind;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Models\Consent;
use App\Models\User;
use App\Models\Verification;
use App\Services\ConsentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 5: the ID and selfie consent travels with the check (decision
| 0012, Q8).
|
| Contract:
| - POST /me/verification requires id_consent_version equal to
|   config('bayanihan.legal.id_consent_version'); missing → 422 "The ID
|   consent is required.", old → 422; both before any file is stored.
| - A 201 stores one id_images consent row with the check's id, the version,
|   the request's ip and user agent, in the submit transaction.
| - A submission refused under the lock leaves no consent row (and no files).
| - Every submission records its own row.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

function submitWithConsent(User $user, array $overrides = [], array $headers = [])
{
    app('auth')->forgetGuards();

    $body = array_filter($overrides + [
        'id_type' => 'philsys',
        'id_image' => UploadedFile::fake()->image('id.jpg', 1200, 800),
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 800, 800),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ], fn ($value) => $value !== null);

    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/verification', $body, $headers + ['Accept' => 'application/json']);
}

function idConsentRows(User $user)
{
    return Consent::query()->where('user_id', $user->id)->where('kind', ConsentKind::IdImages->value)->get();
}

it('refuses a missing ID consent with 422 and stores nothing', function () {
    $user = User::factory()->tier1()->create();

    $response = submitWithConsent($user, ['id_consent_version' => null]);

    AuthFixtures::assertValidationError($response, 'id_consent_version');
    expect($response->json('errors.id_consent_version.0'))->toBe('The ID consent is required.')
        ->and(Storage::disk('private')->allFiles())->toBe([])
        ->and(Verification::query()->count())->toBe(0)
        ->and(idConsentRows($user))->toHaveCount(0);
});

it('refuses an old ID consent version with 422 and stores nothing', function () {
    $user = User::factory()->tier1()->create();

    AuthFixtures::assertValidationError(submitWithConsent($user, ['id_consent_version' => '2020-01-01']), 'id_consent_version');

    expect(Storage::disk('private')->allFiles())->toBe([])
        ->and(Verification::query()->count())->toBe(0)
        ->and(idConsentRows($user))->toHaveCount(0);
});

it('stores the ID consent with the check, the address and the user agent', function () {
    $user = User::factory()->tier1()->create();

    submitWithConsent($user, [], ['User-Agent' => 'BayanihanPWA/1.0'])->assertCreated();

    $verification = Verification::query()->sole();
    $rows = idConsentRows($user);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->verification_id)->toBe($verification->id)
        ->and($rows[0]->version)->toBe(config('bayanihan.legal.id_consent_version'))
        ->and($rows[0]->ip)->toBe('127.0.0.1')
        ->and($rows[0]->user_agent)->toBe('BayanihanPWA/1.0');
});

it('keeps no consent row and no files when the check is refused', function () {
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Pending]);

    submitWithConsent($user)->assertStatus(409)->assertJsonPath('code', 'VERIFICATION_PENDING');

    expect(idConsentRows($user))->toHaveCount(0)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
});

it('records a new consent row for a resubmission after a rejection', function () {
    $user = User::factory()->tier1()->create();

    submitWithConsent($user)->assertCreated();
    Verification::query()->sole()->forceFill(['status' => VerificationStatus::Rejected, 'reject_reason' => VerificationRejectReason::Blurry, 'reviewed_at' => now()])->save();

    submitWithConsent($user)->assertCreated();

    $rows = idConsentRows($user);
    $checks = Verification::query()->orderBy('id')->pluck('id')->all();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('verification_id')->sort()->values()->all())->toBe($checks);
});

it('keeps no check, no consent and no files when recording the consent fails inside the submit', function () {
    $user = User::factory()->tier1()->create();
    app()->instance(ConsentService::class, new class extends ConsentService
    {
        public function recordIdConsent(User $user, Verification $verification, string $version, ?string $ip, ?string $userAgent): Consent
        {
            throw new RuntimeException('consent insert failed');
        }
    });

    submitWithConsent($user)->assertStatus(500);

    expect(Verification::query()->count())->toBe(0)
        ->and(idConsentRows($user))->toHaveCount(0)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
});
