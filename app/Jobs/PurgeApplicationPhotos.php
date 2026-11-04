<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\ApplicationPhoto;
use App\Services\ApplicationService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the application photos of every task that ended more than
 * timers.pin_hide_days ago, files first so a failed delete leaves the row for
 * the next run to retry.
 */
class PurgeApplicationPhotos implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $endedBefore = now()->subDays((int) Settings::get('timers.pin_hide_days'));

        ApplicationPhoto::query()
            ->select(['application_photos.id', 'application_photos.path'])
            ->join('applications', 'applications.id', '=', 'application_photos.application_id')
            ->join('tasks', 'tasks.id', '=', 'applications.task_id')
            ->whereIn('tasks.status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->whereRaw('COALESCE(tasks.completed_at, tasks.cancelled_at) <= ?', [$endedBefore])
            ->chunkById(500, function (Collection $photos): void {
                if (Storage::disk(ApplicationService::PHOTO_DISK)->delete($photos->pluck('path')->all())) {
                    ApplicationPhoto::query()->whereKey($photos->pluck('id')->all())->delete();
                }
            }, 'application_photos.id', 'id');
    }
}
