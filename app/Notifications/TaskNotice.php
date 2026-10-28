<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class TaskNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly NotificationKind $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly string $taskUlid,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind->value;
    }

    /**
     * @return array{kind: string, title: string, body: string, task_ulid: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind->value,
            'title' => $this->title,
            'body' => $this->body,
            'task_ulid' => $this->taskUlid,
        ];
    }
}
