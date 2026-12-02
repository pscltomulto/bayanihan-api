<?php

namespace App\Services;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\IdType;
use App\Enums\NotificationKind;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\AlreadyVerified;
use App\Exceptions\Domain\IdentityMismatch;
use App\Exceptions\Domain\TierTooLow;
use App\Exceptions\Domain\VerificationNotPending;
use App\Exceptions\Domain\VerificationPending;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Models\Wallet;
use App\Notifications\AccountNotice;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Support\JpegImage;
use App\Support\LegalName;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * ID verification: the user submits an ID photo and a selfie (tier 1 → pending),
 * an admin approves (tier 2) or rejects. Lock order: the user row, then the
 * verification row.
 */
class VerificationService
{
    /** Owner decision O7: moderators read the logs, so no log names the points a dormant account holds. */
    public const DORMANT_NOTE = 'dormant account, first ID check';

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly ConsentService $consents,
    ) {}

    public const DISK = 'private';

    public const MIN_AGE = 18;

    public const IMAGE_MAX_SIDE = 2048;

    /**
     * Store both images on the private disk and open a pending verification,
     * recording the ID and selfie consent given with it in the same transaction.
     *
     * @throws AlreadyVerified|TierTooLow|VerificationPending
     */
    public function submit(User $user, IdType $idType, UploadedFile $idImage, UploadedFile $selfie, string $consentVersion, ?string $ip, ?string $userAgent): Verification
    {
        // Checked before storing anything, and again under the lock.
        $this->assertCanSubmit($user);

        $paths = [];

        try {
            $paths[] = $idPath = $this->store($user, $idImage, 'id_image');
            $paths[] = $selfiePath = $this->store($user, $selfie, 'selfie');

            return DB::transaction(function () use ($user, $idType, $idPath, $selfiePath, $consentVersion, $ip, $userAgent): Verification {
                $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $this->assertCanSubmit($user);

                $verification = new Verification;
                $verification->forceFill([
                    'user_id' => $user->id,
                    'id_type' => $idType,
                    'id_image_path' => $idPath,
                    'selfie_path' => $selfiePath,
                    'status' => VerificationStatus::Pending,
                ])->save();
                $this->consents->recordIdConsent($user, $verification, $consentVersion, $ip, $userAgent);

                return $verification->refresh();
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($paths);

            throw $e;
        }
    }

    /**
     * Approve with the legal name and birth date (Y-m-d) read from the ID. The
     * check is rejected instead, without an exception, when the user is under 18
     * on the review date in Manila (underage) or the account is closed or
     * deleted (other). A re-verification of an approved identity is refused
     * with IDENTITY_MISMATCH unless the name and birth date match the stored
     * ones (owner decision O5).
     *
     * @throws AuthorizationException|AdminSelfAction|VerificationNotPending|InvalidArgumentException|IdentityMismatch
     */
    public function approve(Verification $verification, AdminUser $admin, string $legalName, string $birthDate): Verification
    {
        $birth = self::parseBirthDate($birthDate);

        return $this->review($verification, $admin, function (Verification $verification, User $user) use ($admin, $legalName, $birth): void {
            if ($user->trashed() || $user->status === UserStatus::Closed) {
                $this->markRejected($verification, $user, $admin, VerificationRejectReason::Other, 'account closed');

                return;
            }

            $compares = self::comparesIdentity($verification, $user);

            if ($compares && ! self::sameIdentity($user, $legalName, $birth)) {
                throw new IdentityMismatch;
            }

            $today = CarbonImmutable::today((string) config('app.display_timezone'));

            if ($birth->addYears(self::MIN_AGE)->greaterThan($today)) {
                $this->markRejected($verification, $user, $admin, VerificationRejectReason::Underage);

                return;
            }

            $verification->forceFill([
                'status' => VerificationStatus::Approved,
                'reject_reason' => null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $tierBefore = $user->tier;
            $user->forceFill(['legal_name' => $legalName, 'birth_date' => $birth->toDateString(), 'tier' => Tier::IdVerified]);

            $dormant = false;

            if (self::isReverification($verification, $user)) {
                $user->reverify_required_at = null;

                if (! $compares) {
                    $dormant = true;
                    $user->dormant_review_required_at = now();
                }
            }

            $user->save();

            $this->log($admin, AdminAction::VerifyApprove, $verification,
                $dormant ? 'ID approved ('.self::DORMANT_NOTE.')' : 'ID approved',
                ['tier' => $tierBefore->value],
                ['tier' => Tier::IdVerified->value] + ($dormant ? ['dormant_review' => true] : []));
            $user->notify(new AccountNotice(NotificationKind::VerificationResult, 'ID verified', 'Your ID check was approved. You are now ID verified.'));
        });
    }

    /**
     * @throws AuthorizationException|AdminSelfAction|VerificationNotPending
     */
    public function reject(Verification $verification, AdminUser $admin, VerificationRejectReason $reason): Verification
    {
        return $this->review($verification, $admin, function (Verification $verification, User $user) use ($admin, $reason): void {
            $this->markRejected($verification, $user, $admin, $reason);
        });
    }

    /**
     * Check the reviewer, lock the user and the verification, re-read the
     * stored status and apply the review in one transaction.
     *
     * @param  Closure(Verification, User): void  $apply
     */
    private function review(Verification $verification, AdminUser $admin, Closure $apply): Verification
    {
        return DB::transaction(function () use ($verification, $admin, $apply): Verification {
            $this->gate->authorize($admin, AdminAbility::VerificationsReview);
            $user = User::withTrashed()->whereKey($verification->user_id)->lockForUpdate()->firstOrFail();
            $verification = Verification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $this->gate->assertNotSelf($admin, $verification);

            if ($verification->status !== VerificationStatus::Pending) {
                throw new VerificationNotPending;
            }

            $apply($verification, $user);

            return $verification;
        });
    }

    private function markRejected(Verification $verification, User $user, AdminUser $admin, VerificationRejectReason $reason, ?string $note = null): void
    {
        $verification->forceFill([
            'status' => VerificationStatus::Rejected,
            'reject_reason' => $reason,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ])->save();

        $this->log($admin, AdminAction::VerifyReject, $verification, "ID rejected: {$reason->value}".($note === null ? '' : " ({$note})"));

        if (! $user->trashed() && $user->status !== UserStatus::Closed) {
            $user->notify(new AccountNotice(NotificationKind::VerificationResult, 'ID not approved', self::rejectionMessage($reason)));
        }
    }

    private static function rejectionMessage(VerificationRejectReason $reason): string
    {
        $again = ' You can send a new ID check in the app.';

        return match ($reason) {
            VerificationRejectReason::Blurry => 'The photos were not clear enough to read.'.$again,
            VerificationRejectReason::NameMismatch => 'The name on the ID does not match your profile.'.$again,
            VerificationRejectReason::Expired => 'The ID has expired.'.$again,
            VerificationRejectReason::Underage => 'You must be 18 or older to be ID verified.',
            VerificationRejectReason::Other => 'Your ID check could not be approved.'.$again,
        };
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function log(AdminUser $admin, AdminAction $action, Verification $verification, string $reason, array $before = [], array $after = []): void
    {
        $this->logger->write(
            $admin,
            $action,
            $verification,
            $reason,
            ['status' => VerificationStatus::Pending->value] + $before,
            ['status' => $verification->status->value] + $after,
        );
    }

    /**
     * A calendar date in Manila; overflowing dates such as 1995-02-30 are refused.
     */
    private static function parseBirthDate(string $birthDate): CarbonImmutable
    {
        try {
            $birth = CarbonImmutable::createFromFormat('!Y-m-d', $birthDate, (string) config('app.display_timezone'));
        } catch (Throwable) {
            $birth = null;
        }

        if (! $birth instanceof CarbonImmutable || $birth->format('Y-m-d') !== $birthDate) {
            throw new InvalidArgumentException("The birth date [{$birthDate}] is not a valid Y-m-d date.");
        }

        return $birth;
    }

    private function assertCanSubmit(User $user): void
    {
        $statuses = $user->verifications()->pluck('status');
        $reverifying = $user->tier === Tier::IdVerified && $user->reverify_required_at !== null;

        if (! $reverifying && ($user->tier === Tier::IdVerified || $this->hasCurrentApproval($user))) {
            throw new AlreadyVerified;
        }

        if ($user->tier === Tier::PhoneVerified) {
            throw new TierTooLow;
        }

        if ($statuses->contains(VerificationStatus::Pending)) {
            throw new VerificationPending;
        }
    }

    /**
     * Only a check sent after the 90-day stamp answers it; an older pending one does not.
     */
    public static function isReverification(Verification $verification, User $user): bool
    {
        return $user->reverify_required_at !== null
            && $verification->created_at !== null
            && $verification->created_at->gte($user->reverify_required_at);
    }

    /**
     * A re-verification of an identity already approved once (a stored name,
     * or an approved check on file, revoked or not); a stamped user's first
     * ID check has nothing to compare with.
     */
    public static function comparesIdentity(Verification $verification, User $user): bool
    {
        return self::isReverification($verification, $user)
            && ($user->legal_name !== null || $user->verifications()->where('status', VerificationStatus::Approved)->exists());
    }

    /**
     * Owner decision O6: a stamped user's first ID check — nothing on file to
     * compare, so their first cash-out after approval is held for staff.
     */
    public static function isDormantFirstCheck(Verification $verification, User $user): bool
    {
        return self::isReverification($verification, $user) && ! self::comparesIdentity($verification, $user);
    }

    public static function pointsHeld(User $user): int
    {
        return (int) Wallet::query()->whereKey($user->id)->value(DB::raw('available + locked + pending_cash_out'));
    }

    private static function sameIdentity(User $user, string $legalName, CarbonImmutable $birth): bool
    {
        return LegalName::same((string) $user->legal_name, $legalName)
            && $user->birth_date?->format('Y-m-d') === $birth->format('Y-m-d');
    }

    /**
     * A tier reset keeps the old approved row for history (decision 0008,
     * Q12) and marks it revoked, so only an unrevoked approval still counts.
     */
    private function hasCurrentApproval(User $user): bool
    {
        return $user->verifications()->where('status', VerificationStatus::Approved)->whereNull('revoked_at')->exists();
    }

    private function store(User $user, UploadedFile $image, string $field): string
    {
        $jpeg = JpegImage::reencode($image, $field, self::IMAGE_MAX_SIDE);
        $path = "verifications/{$user->ulid}/".Str::random(40).'.jpg';

        if (! Storage::disk(self::DISK)->put($path, $jpeg)) {
            throw new RuntimeException('The ID image could not be stored.');
        }

        return $path;
    }
}
