<?php

use App\Enums\Tier;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;

/*
| Plan task 5: the ID queue. verifications have no ulid column, so the
| console addresses a review by the USER's ulid (decided in the 8a test
| pass): /admin/verifications/{userUlid} is that user's latest verification
| with the earlier attempts; approve and reject act on their pending one.
|
| Pages: Admin/Verifications/Index (prop verifications: pending only, oldest
| first, each {ulid (the user's), display_name, submitted_at, overdue}) and
| Admin/Verifications/Show (props user, verification, attempts,
| own_account). Opening Show writes one sensitive_view log (Q14); the two
| image routes stream the private files (no-store) and never a signed URL.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('private');
    $this->user = User::factory()->tier1()->create(['display_name' => 'Rosa Dumaguete', 'phone' => '+639171230001', 'created_at' => now()->subDays(20)]);
    $this->idBytes = ImageFixtures::jpegBytes(ImageFixtures::markedImage());
    $this->verification = Verification::factory()->for($this->user)->create(['created_at' => now()->subHours(3)]);
    Storage::disk('private')->put($this->verification->id_image_path, $this->idBytes);
    Storage::disk('private')->put($this->verification->selfie_path, 'selfie-bytes');
});

function reviewUrl(User $user, string $suffix = ''): string
{
    return "/admin/verifications/{$user->ulid}".$suffix;
}

function approveBody(array $overrides = []): array
{
    return $overrides + ['verification_id' => test()->verification->id, 'legal_name' => 'Rosa Maria Dumaguete', 'birth_date' => '1994-03-15'];
}

function rejectBody(string $reason, array $overrides = []): array
{
    return $overrides + ['verification_id' => test()->verification->id, 'reason' => $reason];
}

// --- queue and review page ------------------------------------------------------------

it('lists pending verifications oldest first and marks the ones past 24 hours', function () {
    $older = User::factory()->tier1()->create();
    Verification::factory()->for($older)->create(['created_at' => now()->subHours(30)]);
    Verification::factory()->for(User::factory()->tier2())->create(['status' => VerificationStatus::Approved]);

    $response = AF::get(AF::staff('moderator'), '/admin/verifications');

    AF::assertPage($response, 'Admin/Verifications/Index');
    $items = AF::listOf(AF::props($response), 'verifications');
    expect(array_column($items, 'ulid'))->toBe([$older->ulid, $this->user->ulid])
        ->and(array_column($items, 'overdue'))->toBe([true, false]);
});

it('shows the review page with the profile name, phone, account age and both image links', function () {
    $staff = AF::staff('moderator');

    $response = AF::get($staff, reviewUrl($this->user));

    AF::assertPage($response, 'Admin/Verifications/Show');
    $json = AF::propsJson($response);
    expect($json)->toContain('Rosa Dumaguete')
        ->toContain('+639171230001')
        ->toContain(reviewUrl($this->user, '/images/id'))
        ->toContain(reviewUrl($this->user, '/images/selfie'))
        ->not->toContain($this->verification->id_image_path)
        ->not->toContain('signature=');
    expect(AF::props($response)['own_account'])->toBeFalse();
});

it('lists the earlier attempts with their reject reasons', function () {
    $this->verification->forceFill(['status' => VerificationStatus::Rejected, 'reject_reason' => VerificationRejectReason::Blurry, 'reviewed_at' => now()->subHour()])->save();
    Verification::factory()->for($this->user)->create();

    $attempts = AF::props(AF::get(AF::staff('admin'), reviewUrl($this->user)))['attempts'];

    expect(array_column($attempts, 'reject_reason'))->toContain('blurry');
});

it('writes one sensitive_view log each time the review page is opened', function () {
    $staff = AF::staff('moderator');

    AF::get($staff, reviewUrl($this->user))->assertOk();
    AF::get($staff, reviewUrl($this->user))->assertOk();
    AF::get($staff, reviewUrl($this->user, '/images/id'))->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(3)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['verification'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->verification->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
});

it('marks the reviewer\'s own linked account on the review page', function () {
    $staff = AF::staff('admin', linked: $this->user);

    expect(AF::props(AF::get($staff, reviewUrl($this->user)))['own_account'])->toBeTrue();
});

it('writes no sensitive_view when staff open the review of their own linked account', function () {
    AF::get(AF::staff('admin', linked: $this->user), reviewUrl($this->user))->assertOk();

    expect(AF::sensitiveViews())->toBe(0);
});

// --- images ---------------------------------------------------------------------------

it('streams the ID image to staff, private and never cached', function () {
    $response = AF::get(AF::staff('moderator'), reviewUrl($this->user, '/images/id'));

    $response->assertOk();
    expect($response->streamedContent() ?: $response->getContent())->toBe($this->idBytes)
        ->and($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline');
});

it('streams the selfie on its own route', function () {
    $response = AF::get(AF::staff('admin'), reviewUrl($this->user, '/images/selfie'));

    $response->assertOk();
    expect($response->streamedContent() ?: $response->getContent())->toBe('selfie-bytes');
});

it('answers 429 to the 31st ID image fetch in a minute by one staff member, and not to another', function () {
    $staff = AF::staff('moderator');

    foreach (range(1, 30) as $fetch) {
        expect(AF::get($staff, reviewUrl($this->user, $fetch % 2 === 0 ? '/images/id' : '/images/selfie'))->getStatusCode())->toBe(200, "fetch {$fetch}");
    }

    AF::get($staff, reviewUrl($this->user, '/images/id'))->assertStatus(429);
    AF::get(AF::staff('moderator'), reviewUrl($this->user, '/images/id'))->assertOk();
});

it('writes one sensitive_view on the verification per image fetched', function () {
    $staff = AF::staff('moderator');

    AF::get($staff, reviewUrl($this->user, '/images/id'))->assertOk();
    AF::get($staff, reviewUrl($this->user, '/images/selfie'))->assertOk();
    AF::get($staff, reviewUrl($this->user, '/images/id'))->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(3)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['verification'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->verification->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
});

it('writes no sensitive_view for a purged image or for an image of the staff member\'s own account', function () {
    AF::assertSelfRefused(AF::get(AF::staff('admin', linked: $this->user), reviewUrl($this->user, '/images/id')));

    $this->verification->forceFill(['images_purged_at' => now(), 'id_image_path' => null, 'selfie_path' => null])->save();
    AF::get(AF::staff('admin'), reviewUrl($this->user, '/images/id'))->assertStatus(410);

    expect(AF::sensitiveViews())->toBe(0);
});

it('answers 404 to an unknown image kind', function () {
    AF::get(AF::staff('admin'), reviewUrl($this->user, '/images/passport'))->assertNotFound();
});

it('sends a guest and an app user to the admin login instead of the image', function () {
    AF::assertRedirectsToLogin($this->get(reviewUrl($this->user, '/images/id')));

    $this->actingAs(User::factory()->tier2()->create(), 'web');
    AF::assertRedirectsToLogin($this->get(reviewUrl($this->user, '/images/id')));
});

it('answers 410 for an image deleted after 90 days', function () {
    $this->verification->forceFill(['images_purged_at' => now(), 'id_image_path' => null, 'selfie_path' => null])->save();

    AF::get(AF::staff('admin'), reviewUrl($this->user, '/images/id'))->assertStatus(410);
});

it('never generates a signed URL for an ID image', function () {
    $response = AF::get(AF::staff('admin'), reviewUrl($this->user));

    expect(AF::propsJson($response))->not->toContain('temporary')->not->toContain('X-Amz')->not->toContain('expires=');
});

// --- approve and reject ----------------------------------------------------------------

it('approves: tier 2, legal name and birth date stored, the user told, one verify_approve log', function () {
    $staff = AF::staff('moderator');

    AF::assertFlashSuccess(AF::post($staff, reviewUrl($this->user, '/approve'), approveBody()));

    $user = $this->user->fresh();
    expect($user->tier)->toBe(Tier::IdVerified)
        ->and($user->legal_name)->toBe('Rosa Maria Dumaguete')
        ->and($user->birth_date->format('Y-m-d'))->toBe('1994-03-15')
        ->and($this->verification->fresh()->status)->toBe(VerificationStatus::Approved)
        ->and($this->verification->fresh()->reviewed_by)->toBe($staff->id)
        ->and(A::noticeCount($this->user, 'verification_result'))->toBe(1);
    AF::assertLogged($staff, 'verify_approve', $this->verification, ['tier' => 1], ['tier' => 2]);
});

it('rejects with each reason and tells the user (:dataset)', function (string $reason) {
    $staff = AF::staff('admin');

    AF::assertFlashSuccess(AF::post($staff, reviewUrl($this->user, '/reject'), rejectBody($reason)));

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Rejected)
        ->and($this->verification->fresh()->reject_reason->value)->toBe($reason)
        ->and($this->user->fresh()->tier)->toBe(Tier::ProfileComplete)
        ->and(A::noticeCount($this->user, 'verification_result'))->toBe(1);
    AF::assertLogged($staff, 'verify_reject', $this->verification);
})->with(['blurry', 'name_mismatch', 'expired', 'underage', 'other']);

it('rejects as underage when the birth date makes the user under 18, and logs it', function () {
    $staff = AF::staff('admin');
    $birth = now(config('app.display_timezone'))->subYears(18)->addDay()->format('Y-m-d');

    AF::post($staff, reviewUrl($this->user, '/approve'), approveBody(['birth_date' => $birth]))->assertRedirect();

    expect($this->verification->fresh()->reject_reason)->toBe(VerificationRejectReason::Underage)
        ->and($this->user->fresh()->tier)->toBe(Tier::ProfileComplete);
    AF::assertLogged($staff, 'verify_reject', $this->verification);
});

it('refuses an approval without a legal name, with a long one or with a bad birth date (:dataset)', function (array $body, string $field) {
    $before = AF::state();

    AF::post(AF::staff('admin'), reviewUrl($this->user, '/approve'), $body)->assertSessionHasErrors($field);

    expect(AF::state())->toBe($before);
})->with([
    'no legal name' => [fn () => ['verification_id' => test()->verification->id, 'birth_date' => '1994-03-15'], 'legal_name'],
    'legal name over 120' => [fn () => approveBody(['legal_name' => str_repeat('a', 121)]), 'legal_name'],
    'not a date' => [fn () => approveBody(['birth_date' => '15/03/1994']), 'birth_date'],
    'impossible date' => [fn () => approveBody(['birth_date' => '1994-02-30']), 'birth_date'],
]);

it('refuses a decision that does not name the verification under review (:dataset)', function (string $decision) {
    $before = AF::state();
    $body = $decision === 'approve' ? approveBody() : rejectBody('blurry');
    unset($body['verification_id']);

    AF::post(AF::staff('admin'), reviewUrl($this->user, "/{$decision}"), $body)->assertSessionHasErrors('verification_id');

    expect(AF::state())->toBe($before)
        ->and($this->verification->fresh()->status)->toBe(VerificationStatus::Pending);
})->with(['approve', 'reject']);

it('refuses an unknown reject reason', function () {
    AF::post(AF::staff('admin'), reviewUrl($this->user, '/reject'), rejectBody('ugly'))->assertSessionHasErrors('reason');

    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Pending);
});

it('refuses a second review with VERIFICATION_NOT_PENDING', function () {
    $staff = AF::staff('admin');
    AF::post($staff, reviewUrl($this->user, '/reject'), rejectBody('blurry'));
    $before = AF::state();

    AF::assertFlashError(AF::post($staff, reviewUrl($this->user, '/approve'), approveBody()), 'VERIFICATION_NOT_PENDING');

    expect(AF::state())->toBe($before);
});

it('sends the verification under review so the decision acts on what the reviewer saw', function () {
    $response = AF::get(AF::staff('moderator'), reviewUrl($this->user));

    expect(AF::props($response)['verification']['id'] ?? null)->toBe($this->verification->id);
});

it('refuses a decision from a stale page once the user has sent a new ID (:dataset)', function (string $decision) {
    $staff = AF::staff('admin');
    $seen = $this->verification->id;
    AF::post(AF::staff('admin'), reviewUrl($this->user, '/reject'), ['reason' => 'blurry', 'verification_id' => $seen]);
    $resubmitted = Verification::factory()->for($this->user)->create();
    $before = AF::state();

    $body = $decision === 'approve' ? approveBody(['verification_id' => $seen]) : ['reason' => 'expired', 'verification_id' => $seen];
    AF::assertFlashError(AF::post($staff, reviewUrl($this->user, "/{$decision}"), $body), 'VERIFICATION_NOT_PENDING');

    expect(AF::state())->toBe($before)
        ->and($resubmitted->fresh()->status)->toBe(VerificationStatus::Pending)
        ->and($this->user->fresh()->tier)->toBe(Tier::ProfileComplete);
})->with(['approve', 'reject']);

it('refuses a verification that belongs to another user', function () {
    $other = Verification::factory()->for(User::factory()->tier1())->create();
    $before = AF::state();

    AF::post(AF::staff('admin'), reviewUrl($this->user, '/approve'), approveBody(['verification_id' => $other->id]))->assertNotFound();

    expect(AF::state())->toBe($before)
        ->and($other->fresh()->status)->toBe(VerificationStatus::Pending);
});

it('refuses to let staff review their own linked account', function () {
    $staff = AF::staff('owner', linked: $this->user);
    $before = AF::state();

    AF::assertSelfRefused(AF::post($staff, reviewUrl($this->user, '/approve'), approveBody()));
    AF::assertSelfRefused(AF::post($staff, reviewUrl($this->user, '/reject'), rejectBody('blurry')));

    expect(AF::state())->toBe($before);
});

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = AF::state();

    AF::assertRedirectsToSetup(AF::post(AF::staff('admin', twoFactor: false), reviewUrl($this->user, '/approve'), approveBody()));
    AF::assertRedirectsToLogin(AF::post(AF::staff('admin', active: false), reviewUrl($this->user, '/approve'), approveBody()));

    expect(AF::state())->toBe($before);
});

it('rolls back the approval and its log when the request fails after the log write', function () {
    $staff = AF::staff('admin');
    $before = AF::state();
    AF::failAfterLog();

    AF::post($staff, reviewUrl($this->user, '/approve'), approveBody())->assertStatus(500);

    expect(AF::state())->toBe($before)
        ->and(DB::table('notifications')->count())->toBe(0);
});

// --- deleted accounts -----------------------------------------------------------------

it('keeps a deleted account\'s pending ID in the queue and reviewable, and rejects its approval as other', function () {
    $this->user->delete();
    $staff = AF::staff('admin');

    $items = AF::listOf(AF::props(AF::get($staff, '/admin/verifications')), 'verifications');
    expect(array_column($items, 'ulid'))->toBe([$this->user->ulid]);

    AF::assertPage(AF::get($staff, reviewUrl($this->user)), 'Admin/Verifications/Show');
    AF::get($staff, reviewUrl($this->user, '/images/id'))->assertOk();

    AF::assertFlashSuccess(AF::post($staff, reviewUrl($this->user, '/approve'), approveBody()));
    expect($this->verification->fresh()->status)->toBe(VerificationStatus::Rejected)
        ->and($this->verification->fresh()->reject_reason)->toBe(VerificationRejectReason::Other);
});
