<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Channels\FcmChannel;
use App\Services\Push\Pushable;
use App\Services\Push\PushMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class TaskNotice extends Notification implements Pushable, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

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
        return ['database', FcmChannel::class];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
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

    public function toPush(object $notifiable): PushMessage
    {
        return new PushMessage($this->title, $this->body, ['kind' => $this->kind->value, 'task_ulid' => $this->taskUlid, 'notification_id' => $this->id]);
    }
}
