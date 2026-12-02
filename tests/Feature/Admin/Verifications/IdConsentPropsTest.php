<?php

use App\Enums\ConsentKind;
use App\Models\Consent;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 6: the ID review shows the ID and selfie consent given with
| the check on screen (decision 0012, Q9): prop id_consent = {version,
| given_at}, or null for a check without one (submitted before consent was
| recorded). Every staff role; ip and user_agent never leave the server.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('private');
});

function idConsentProp(string $role, User $user): mixed
{
    $response = AF::get(AF::staff($role), "/admin/verifications/{$user->ulid}")->assertOk();

    expect((string) $response->getContent())->not->toContain('198.51.100.23')->not->toContain('IdAgent/2');

    $props = AF::props($response);

    return array_key_exists('id_consent', $props) ? $props['id_consent'] : 'missing';
}

it('shows the consent version and time of the check under review to :dataset', function (string $role) {
    $this->freezeSecond();
    $user = User::factory()->tier1()->create();
    $old = Verification::factory()->for($user)->create(['status' => 'rejected', 'reject_reason' => 'blurry', 'reviewed_at' => now()->subDay()]);
    $latest = Verification::factory()->for($user)->create();
    Consent::factory()->create(['user_id' => $user->id, 'kind' => ConsentKind::IdImages, 'version' => '2026-11-01', 'verification_id' => $old->id, 'accepted_at' => now()->subDays(2)]);
    Consent::factory()->create([
        'user_id' => $user->id, 'kind' => ConsentKind::IdImages, 'version' => '2026-12-01', 'verification_id' => $latest->id,
        'ip' => '198.51.100.23', 'user_agent' => 'IdAgent/2', 'accepted_at' => now()->subMinutes(5),
    ]);

    expect(idConsentProp($role, $user))->toBe([
        'version' => '2026-12-01',
        'given_at' => now()->subMinutes(5)->toIso8601ZuluString(),
    ]);
})->with(['owner', 'admin', 'moderator']);

it('shows null for a check with no recorded consent', function () {
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create();

    expect(idConsentProp('moderator', $user))->toBeNull();
});
