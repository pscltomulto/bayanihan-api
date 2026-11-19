<?php

namespace App\Jobs;

use App\Enums\VerificationStatus;
use App\Models\Verification;
use App\Services\VerificationService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Deletes the ID and selfie images of every approved or rejected check
 * reviewed more than timers.id_image_purge_days ago (spec §5, decision 0010
 * Q9); only the decision is kept. Files go first, so a file that could not be
 * deleted keeps its row unpurged for the next run to retry.
 */
class PurgeIdImages implements ShouldQueue
{
    use Queueable;

    public const BATCH = 500;

    public function handle(): void
    {
        $days = Settings::get('timers.id_image_purge_days');

        // A missing setting would read as 0 days and purge every reviewed ID.
        if (! is_int($days) || $days < 1) {
            throw new RuntimeException('timers.id_image_purge_days must be a positive number of days.');
        }

        Verification::query()
            ->select(['id', 'id_image_path', 'selfie_path'])
            ->whereNull('images_purged_at')
            ->whereIn('status', [VerificationStatus::Approved->value, VerificationStatus::Rejected->value])
            ->where('reviewed_at', '<=', now()->subDays($days))
            ->chunkById(self::BATCH, fn (Collection $verifications) => $this->purge($verifications));
    }

    /**
     * @param  Collection<int, Verification>  $verifications
     */
    private function purge(Collection $verifications): void
    {
        $disk = Storage::disk(VerificationService::DISK);
        $paths = fn (Verification $verification): array => array_values(array_filter([$verification->id_image_path, $verification->selfie_path]));

        try {
            $deleted = $disk->delete($verifications->flatMap($paths)->all());
        } catch (Throwable) {
            $deleted = false;
        }

        if ($deleted) {
            $this->forget($verifications->pluck('id')->all());

            return;
        }

        $gone = [];

        foreach ($verifications as $verification) {
            try {
                if (! $disk->delete($paths($verification)) && collect($paths($verification))->contains(fn (string $path) => $disk->exists($path))) {
                    throw new RuntimeException("Could not delete the ID images of verification {$verification->id}; the next run retries them.");
                }

                $gone[] = $verification->id;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->forget($gone);
    }

    /**
     * @param  list<int>  $ids
     */
    private function forget(array $ids): void
    {
        if ($ids !== []) {
            Verification::query()->whereIn('id', $ids)->whereNull('images_purged_at')
                ->update(['id_image_path' => null, 'selfie_path' => null, 'images_purged_at' => now()]);
        }
    }
}
