<?php

use App\Enums\ConsentKind;
use App\Models\Consent;
use App\Models\User;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 6: the user page shows the Terms and Privacy acceptance
| (decision 0012, Q9): prop consent = {terms_version, privacy_version,
| accepted_at, current} from the latest rows, or null when either was never
| accepted. Every staff role sees it; ip and user_agent never leave the
| server. Read-only: no admin action, no extra log.
*/

beforeEach(function () {
    AuthFixtures::boot();
});

function consentProp(string $role, User $user): mixed
{
    $response = AF::get(AF::staff($role), "/admin/users/{$user->ulid}")->assertOk();

    expect((string) $response->getContent())->not->toContain('203.0.113.9')->not->toContain('ConsentAgent/9');

    $props = AF::props($response);

    return array_key_exists('consent', $props) ? $props['consent'] : 'missing';
}

it('shows the accepted versions and time to :dataset', function (string $role) {
    $this->freezeSecond();
    $user = User::factory()->withoutConsent()->create();
    foreach ([ConsentKind::Terms, ConsentKind::Privacy] as $kind) {
        Consent::factory()->create([
            'user_id' => $user->id, 'kind' => $kind, 'version' => '2026-12-01',
            'ip' => '203.0.113.9', 'user_agent' => 'ConsentAgent/9', 'accepted_at' => now()->subHour(),
        ]);
    }

    expect(consentProp($role, $user))->toBe([
        'terms_version' => '2026-12-01',
        'privacy_version' => '2026-12-01',
        'accepted_at' => now()->subHour()->toIso8601ZuluString(),
        'current' => true,
    ]);
})->with(['owner', 'admin', 'moderator']);

it('shows null for a user who never accepted', function () {
    expect(consentProp('moderator', User::factory()->withoutConsent()->create()))->toBeNull();
});

it('marks an acceptance of an older version as not current', function () {
    $user = User::factory()->create();
    config()->set('bayanihan.legal.terms_version', '2027-04-01');

    expect(consentProp('admin', $user))->toMatchArray(['terms_version' => '2026-12-01', 'current' => false]);
});
