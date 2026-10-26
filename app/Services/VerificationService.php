<?php

namespace App\Services;

use App\Enums\AdminAction;
use App\Enums\IdType;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\AlreadyVerified;
use App\Exceptions\Domain\TierTooLow;
use App\Exceptions\Domain\VerificationNotPending;
use App\Exceptions\Domain\VerificationPending;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Support\JpegImage;
use Carbon\CarbonImmutable;
use Closure;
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
    public const DISK = 'private';

    public const MIN_AGE = 18;

    public const IMAGE_MAX_SIDE = 2048;

    /**
     * Store both images on the private disk and open a pending verification.
     *
     * @throws AlreadyVerified|TierTooLow|VerificationPending
     */
    public function submit(User $user, IdType $idType, UploadedFile $idImage, UploadedFile $selfie): Verification
    {
        // Checked before storing anything, and again under the lock.
        $this->assertCanSubmit($user);

        $paths = [];

        try {
            $paths[] = $idPath = $this->store($user, $idImage, 'id_image');
            $paths[] = $selfiePath = $this->store($user, $selfie, 'selfie');

            return DB::transaction(function () use ($user, $idType, $idPath, $selfiePath): Verification {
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
     * deleted (other).
     *
     * @throws VerificationNotPending|InvalidArgumentException
     */
    public function approve(Verification $verification, AdminUser $admin, string $legalName, string $birthDate): Verification
    {
        $birth = self::parseBirthDate($birthDate);

        return $this->review($verification, function (Verification $verification, User $user) use ($admin, $legalName, $birth): void {
            if ($user->trashed() || $user->status === UserStatus::Closed) {
                $this->markRejected($verification, $admin, VerificationRejectReason::Other, 'account closed');

                return;
            }

            $today = CarbonImmutable::today((string) config('app.display_timezone'));

            if ($birth->addYears(self::MIN_AGE)->greaterThan($today)) {
                $this->markRejected($verification, $admin, VerificationRejectReason::Underage);

                return;
            }

            $verification->forceFill([
                'status' => VerificationStatus::Approved,
                'reject_reason' => null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $tierBefore = $user->tier;
            $user->forceFill(['legal_name' => $legalName, 'birth_date' => $birth->toDateString(), 'tier' => Tier::IdVerified])->save();

            $this->log($admin, AdminAction::VerifyApprove, $verification, 'ID approved', ['tier' => $tierBefore->value], ['tier' => Tier::IdVerified->value]);
        });
    }

    /**
     * @throws VerificationNotPending
     */
    public function reject(Verification $verification, AdminUser $admin, VerificationRejectReason $reason): Verification
    {
        return $this->review($verification, function (Verification $verification) use ($admin, $reason): void {
            $this->markRejected($verification, $admin, $reason);
        });
    }

    /**
     * Lock the user and the verification, re-read the stored status and apply
     * the review in one transaction.
     *
     * @param  Closure(Verification, User): void  $apply
     */
    private function review(Verification $verification, Closure $apply): Verification
    {
        return DB::transaction(function () use ($verification, $apply): Verification {
            $user = User::withTrashed()->whereKey($verification->user_id)->lockForUpdate()->firstOrFail();
            $verification = Verification::query()->whereKey($verification->id)->lockForUpdate()->firstOrFail();

            if ($verification->status !== VerificationStatus::Pending) {
                throw new VerificationNotPending;
            }

            $apply($verification, $user);

            return $verification;
        });
    }

    private function markRejected(Verification $verification, AdminUser $admin, VerificationRejectReason $reason, ?string $note = null): void
    {
        $verification->forceFill([
            'status' => VerificationStatus::Rejected,
            'reject_reason' => $reason,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ])->save();

        $this->log($admin, AdminAction::VerifyReject, $verification, "ID rejected: {$reason->value}".($note === null ? '' : " ({$note})"));
    }

    /**
     * Golden rule 10: every admin action writes admin_logs in the same transaction.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function log(AdminUser $admin, AdminAction $action, Verification $verification, string $reason, array $before = [], array $after = []): void
    {
        (new AdminLog)->forceFill([
            'admin_user_id' => $admin->id,
            'role' => $admin->role,
            'action' => $action,
            'subject_type' => $verification->getMorphClass(),
            'subject_id' => $verification->id,
            'before' => ['status' => VerificationStatus::Pending->value] + $before,
            'after' => ['status' => $verification->status->value] + $after,
            'reason' => $reason,
            'ip' => request()->ip() ?? '127.0.0.1',
        ])->save();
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

        if ($user->tier === Tier::IdVerified || $statuses->contains(VerificationStatus::Approved)) {
            throw new AlreadyVerified;
        }

        if ($user->tier === Tier::PhoneVerified) {
            throw new TierTooLow;
        }

        if ($statuses->contains(VerificationStatus::Pending)) {
            throw new VerificationPending;
        }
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
