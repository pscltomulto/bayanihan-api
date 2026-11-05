<?php

namespace App\Jobs;

use App\Enums\ReportStatus;
use App\Enums\TaskStatus;
use App\Models\ApplicationPhoto;
use App\Services\ApplicationService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deletes the application photos of every task that ended more than
 * timers.pin_hide_days ago, files first so a file that could not be deleted
 * keeps its row for the next run to retry. A task with an open report on it or
 * on one of its chat messages keeps its photos (decision 0007 Q19).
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
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reports')
                ->where('reports.reportable_type', 'task')->whereColumn('reports.reportable_id', 'tasks.id')->where('reports.status', ReportStatus::Open->value))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('chat_messages AS reported_messages')
                ->join('reports AS reports_on_messages', function ($join) {
                    $join->on('reports_on_messages.reportable_id', '=', 'reported_messages.id')
                        ->where('reports_on_messages.reportable_type', 'chat_message')->where('reports_on_messages.status', ReportStatus::Open->value);
                })
                ->whereColumn('reported_messages.task_id', 'tasks.id'))
            ->chunkById(500, fn (Collection $photos) => $this->purge($photos), 'application_photos.id', 'id');
    }

    /**
     * @param  Collection<int, ApplicationPhoto>  $photos
     */
    private function purge(Collection $photos): void
    {
        $disk = Storage::disk(ApplicationService::PHOTO_DISK);

        if ($disk->delete($photos->pluck('path')->all())) {
            ApplicationPhoto::query()->whereKey($photos->pluck('id')->all())->delete();

            return;
        }

        $gone = [];

        foreach ($photos as $photo) {
            if ($disk->delete($photo->path) || ! $disk->exists($photo->path)) {
                $gone[] = $photo->id;
            } else {
                report(new RuntimeException("Could not delete application photo {$photo->id}; the next run retries it."));
            }
        }

        ApplicationPhoto::query()->whereKey($gone)->delete();
    }
}
