<?php

namespace App\Services;

use App\Enums\ConsentKind;
use App\Models\Consent;
use App\Models\User;
use App\Models\Verification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Terms, Privacy notice and ID/selfie consent (decision 0012). The current
 * versions live in config('bayanihan.legal'); the client sends the version it
 * showed and only the current one is accepted. Rows are insert-only evidence.
 */
class ConsentService
{
    /**
     * Record the current Terms and Privacy versions the user has not accepted
     * yet. Returns false when both were already accepted (nothing inserted).
     *
     * @throws InvalidArgumentException when a version is not the current one
     */
    public function acceptTerms(User $user, string $termsVersion, string $privacyVersion, ?string $ip, ?string $userAgent): bool
    {
        $wanted = [
            ConsentKind::Terms->value => self::current(ConsentKind::Terms, $termsVersion),
            ConsentKind::Privacy->value => self::current(ConsentKind::Privacy, $privacyVersion),
        ];

        return DB::transaction(function () use ($user, $wanted, $ip, $userAgent): bool {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $added = false;

            foreach ($wanted as $kind => $version) {
                if ($this->hasAccepted($user, ConsentKind::from($kind), $version)) {
                    continue;
                }

                $this->insert($user, ConsentKind::from($kind), $version, null, $ip, $userAgent);
                $added = true;
            }

            return $added;
        });
    }

    public function needsTerms(User $user): bool
    {
        return $this->latestTermsAcceptance($user) === null;
    }

    /**
     * When the user finished accepting the current Terms and Privacy versions,
     * or null while either is missing.
     */
    public function latestTermsAcceptance(User $user): ?CarbonImmutable
    {
        $times = [];

        foreach ([ConsentKind::Terms, ConsentKind::Privacy] as $kind) {
            $time = $user->consents()
                ->where('kind', $kind->value)
                ->where('version', self::version($kind))
                ->max('accepted_at');

            if ($time === null) {
                return null;
            }

            $times[] = CarbonImmutable::parse($time, 'UTC');
        }

        return max($times);
    }

    /**
     * Record the ID/selfie consent given with a check. Call it inside the
     * transaction that creates the verification, so a refused check keeps no row.
     *
     * @throws InvalidArgumentException when the version is not the current one
     */
    public function recordIdConsent(User $user, Verification $verification, string $version, ?string $ip, ?string $userAgent): Consent
    {
        return $this->insert($user, ConsentKind::IdImages, self::current(ConsentKind::IdImages, $version), $verification->id, $ip, $userAgent);
    }

    /**
     * The user's latest Terms and Privacy acceptance, for the console, or null
     * while either was never accepted. Never the address or user agent.
     *
     * @return array{terms_version: string, privacy_version: string, accepted_at: CarbonImmutable, current: bool}|null
     */
    public function latestTermsRecord(User $user): ?array
    {
        $latest = [];

        foreach ([ConsentKind::Terms, ConsentKind::Privacy] as $kind) {
            $row = $user->consents()->where('kind', $kind->value)->orderByDesc('accepted_at')->orderByDesc('id')->first();

            if ($row === null) {
                return null;
            }

            $latest[$kind->value] = $row;
        }

        return [
            'terms_version' => $latest['terms']->version,
            'privacy_version' => $latest['privacy']->version,
            'accepted_at' => max($latest['terms']->accepted_at, $latest['privacy']->accepted_at),
            'current' => ! $this->needsTerms($user),
        ];
    }

    public function idConsentFor(Verification $verification): ?Consent
    {
        return Consent::query()
            ->where('verification_id', $verification->id)
            ->where('kind', ConsentKind::IdImages->value)
            ->orderByDesc('id')
            ->first();
    }

    public static function version(ConsentKind $kind): string
    {
        return (string) config(match ($kind) {
            ConsentKind::Terms => 'bayanihan.legal.terms_version',
            ConsentKind::Privacy => 'bayanihan.legal.privacy_version',
            ConsentKind::IdImages => 'bayanihan.legal.id_consent_version',
        });
    }

    private static function current(ConsentKind $kind, string $version): string
    {
        if ($version !== self::version($kind)) {
            throw new InvalidArgumentException("The {$kind->value} version {$version} is not the current one.");
        }

        return $version;
    }

    private function hasAccepted(User $user, ConsentKind $kind, string $version): bool
    {
        return $user->consents()->where('kind', $kind->value)->where('version', $version)->exists();
    }

    private function insert(User $user, ConsentKind $kind, string $version, ?int $verificationId, ?string $ip, ?string $userAgent): Consent
    {
        $consent = new Consent;
        $consent->forceFill([
            'user_id' => $user->id,
            'kind' => $kind,
            'version' => $version,
            'verification_id' => $verificationId,
            'ip' => $ip === null ? null : mb_substr($ip, 0, 45),
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
            'accepted_at' => now(),
        ])->save();

        return $consent;
    }
}
