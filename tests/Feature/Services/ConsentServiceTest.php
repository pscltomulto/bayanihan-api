<?php

use App\Enums\ConsentKind;
use App\Models\Consent;
use App\Models\User;
use App\Models\Verification;
use App\Services\ConsentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/*
| Run I1b task 2: consent storage (decision 0012, Q4, Q5).
|
| Contract:
| - consents is insert-only: updating or deleting a Consent throws, and only
|   ConsentService writes the table (source scan of app/ and routes/).
| - acceptTerms(user, terms, privacy, ip, ua) inserts the current kinds the
|   user has not accepted yet, with ip and the user agent cut to 255
|   characters, and returns whether it added rows. A version other than the
|   current config value throws InvalidArgumentException.
| - needsTerms is true until both current versions are accepted, and again
|   after either version is bumped in config.
| - The user factory creates consented users; withoutConsent() does not.
*/

function consents(): ConsentService
{
    return app(ConsentService::class);
}

function currentTerms(): string
{
    return (string) config('bayanihan.legal.terms_version');
}

function currentPrivacy(): string
{
    return (string) config('bayanihan.legal.privacy_version');
}

it('keeps the current versions in config as date strings', function () {
    foreach (['terms_version', 'privacy_version', 'id_consent_version'] as $key) {
        expect(config("bayanihan.legal.{$key}"))->toBeString()->toMatch('/^\d{4}-\d{2}-\d{2}$/');
    }
});

it('creates consented users by default and none with withoutConsent()', function () {
    $consented = User::factory()->create();
    $fresh = User::factory()->withoutConsent()->create();

    expect($consented->consents()->pluck('kind')->map->value->all())->toEqualCanonicalizing(['terms', 'privacy'])
        ->and(consents()->needsTerms($consented))->toBeFalse()
        ->and($fresh->consents()->count())->toBe(0)
        ->and(consents()->needsTerms($fresh))->toBeTrue();
});

it('records terms and privacy with the address and the user agent cut to 255 characters', function () {
    $user = User::factory()->withoutConsent()->create();
    $agent = str_repeat('Mozilla/5.0 ', 40);

    expect(consents()->acceptTerms($user, currentTerms(), currentPrivacy(), '203.0.113.7', $agent))->toBeTrue();

    $rows = Consent::query()->where('user_id', $user->id)->orderBy('kind')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('kind')->map->value->all())->toEqualCanonicalizing(['terms', 'privacy']);

    foreach ($rows as $row) {
        expect($row->version)->toBe($row->kind === ConsentKind::Terms ? currentTerms() : currentPrivacy())
            ->and($row->ip)->toBe('203.0.113.7')
            ->and($row->user_agent)->toBe(mb_substr($agent, 0, 255))
            ->and($row->verification_id)->toBeNull()
            ->and($row->accepted_at)->toBeInstanceOf(CarbonImmutable::class);
    }

    expect(consents()->needsTerms($user))->toBeFalse()
        ->and(consents()->latestTermsAcceptance($user))->toBeInstanceOf(CarbonImmutable::class);
});

it('adds nothing when the current versions are already accepted', function () {
    $user = User::factory()->withoutConsent()->create();
    consents()->acceptTerms($user, currentTerms(), currentPrivacy(), null, null);

    expect(consents()->acceptTerms($user, currentTerms(), currentPrivacy(), null, null))->toBeFalse()
        ->and($user->consents()->count())->toBe(2);
});

it('asks again after a Terms bump and records only the new Terms row', function () {
    $user = User::factory()->withoutConsent()->create();
    consents()->acceptTerms($user, currentTerms(), currentPrivacy(), null, null);

    config()->set('bayanihan.legal.terms_version', '2027-01-15');

    expect(consents()->needsTerms($user))->toBeTrue()
        ->and(consents()->latestTermsAcceptance($user))->toBeNull()
        ->and(consents()->acceptTerms($user, '2027-01-15', currentPrivacy(), null, null))->toBeTrue()
        ->and($user->consents()->where('kind', 'terms')->pluck('version')->sort()->values()->all())->toBe(['2026-12-01', '2027-01-15'])
        ->and($user->consents()->where('kind', 'privacy')->count())->toBe(1)
        ->and(consents()->needsTerms($user))->toBeFalse();
});

it('refuses a version that is not the current one', function (string $terms, string $privacy) {
    $user = User::factory()->withoutConsent()->create();

    expect(fn () => consents()->acceptTerms($user, $terms, $privacy, null, null))->toThrow(InvalidArgumentException::class)
        ->and($user->consents()->count())->toBe(0);
})->with([
    'old terms' => ['2020-01-01', '2026-12-01'],
    'old privacy' => ['2026-12-01', '2020-01-01'],
]);

it('records the ID consent linked to the check', function () {
    $user = User::factory()->tier1()->create();
    $verification = Verification::factory()->create(['user_id' => $user->id]);

    $row = consents()->recordIdConsent($user, $verification, (string) config('bayanihan.legal.id_consent_version'), '198.51.100.4', 'Agent');

    expect($row->kind)->toBe(ConsentKind::IdImages)
        ->and($row->verification_id)->toBe($verification->id)
        ->and($row->version)->toBe(config('bayanihan.legal.id_consent_version'))
        ->and($row->ip)->toBe('198.51.100.4');

    expect(fn () => consents()->recordIdConsent($user, $verification, '2020-01-01', null, null))->toThrow(InvalidArgumentException::class);
});

it('refuses to update or delete a consent row', function () {
    $row = User::factory()->create()->consents()->firstOrFail();

    expect(fn () => $row->forceFill(['version' => 'x'])->save())->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class)
        ->and(fn () => Consent::query()->whereKey($row->id)->update(['version' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => Consent::query()->whereKey($row->id)->delete())->toThrow(LogicException::class);
});

it('writes consents only from ConsentService', function () {
    $patterns = [
        '/\bConsent::(create|forceCreate|insert|insertGetId|insertOrIgnore|upsert|updateOrCreate|firstOrCreate|updateOrInsert)\b/',
        '/\bnew\s+\\\\?(App\\\\Models\\\\)?Consent\b(?!Kind)/',
        '/DB::table\(\s*[\'"]consents[\'"]\s*\)[^;]*->\s*(update|insert|insertGetId|insertOrIgnore|upsert|updateOrInsert|delete|truncate)\s*\(/s',
        '/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+`?consents\b/i',
        '/->consents\(\)\s*->\s*(create|createMany|save|saveMany|insert|update|delete|forceCreate)\s*\(/',
    ];
    $offenders = [];

    foreach (['app', 'routes'] as $root) {
        foreach (File::allFiles(base_path($root)) as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');

            if ($relative === 'app/Services/ConsentService.php' || ! str_ends_with($relative, '.php')) {
                continue;
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = $relative;
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
