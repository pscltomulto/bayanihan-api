<?php

namespace App\Jobs;

use App\Enums\ReportStatus;
use App\Enums\TaskStatus;
use App\Models\ChatMessage;
use App\Services\ChatService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deletes the chat images of every task that ended more than
 * timers.chat_image_purge_days ago, in every pairing (owner decision, decision
 * 0006). The message row stays with image_path null, so the app shows an image
 * message without a url as removed. Files go first, so a file that could not
 * be deleted keeps its path for the next run to retry. A task with an open
 * report on it or on one of its chat messages keeps its images (decision 0007 Q19).
 */
class PurgeChatImages implements ShouldQueue
{
    use Queueable;

    public const BATCH = 500;

    public function handle(): void
    {
        $days = Settings::get('timers.chat_image_purge_days');

        // A missing setting would read as 0 days and purge every ended chat.
        if (! is_int($days) || $days < 1) {
            throw new RuntimeException('timers.chat_image_purge_days must be a positive number of days.');
        }

        ChatMessage::query()
            ->select(['chat_messages.id', 'chat_messages.image_path'])
            ->join('tasks', 'tasks.id', '=', 'chat_messages.task_id')
            ->whereNotNull('chat_messages.image_path')
            ->whereIn('tasks.status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->whereRaw('COALESCE(tasks.completed_at, tasks.cancelled_at) <= ?', [now()->subDays($days)])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reports')
                ->where('reports.reportable_type', 'task')->whereColumn('reports.reportable_id', 'tasks.id')->where('reports.status', ReportStatus::Open->value))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('chat_messages AS reported_messages')
                ->join('reports AS reports_on_messages', function ($join) {
                    $join->on('reports_on_messages.reportable_id', '=', 'reported_messages.id')
                        ->where('reports_on_messages.reportable_type', 'chat_message')->where('reports_on_messages.status', ReportStatus::Open->value);
                })
                ->whereColumn('reported_messages.task_id', 'tasks.id'))
            ->chunkById(self::BATCH, fn (Collection $messages) => $this->purge($messages), 'chat_messages.id', 'id');
    }

    /**
     * @param  Collection<int, ChatMessage>  $messages
     */
    private function purge(Collection $messages): void
    {
        $disk = Storage::disk(ChatService::IMAGE_DISK);

        if ($disk->delete($messages->pluck('image_path')->all())) {
            $this->forget($messages->pluck('id')->all());

            return;
        }

        $gone = [];

        foreach ($messages as $message) {
            $path = (string) $message->image_path;

            if ($disk->delete($path) || ! $disk->exists($path)) {
                $gone[] = $message->id;
            } else {
                report(new RuntimeException("Could not delete chat image {$message->id}; the next run retries it."));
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
            DB::table('chat_messages')->whereIn('id', $ids)->update(['image_path' => null]);
        }
    }
}
