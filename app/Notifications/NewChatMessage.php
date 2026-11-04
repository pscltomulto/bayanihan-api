<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Channels\FcmChannel;
use App\Services\Push\Pushable;
use App\Services\Push\PushMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * new_message (decision 0006 #16): a database row only for the first unread
 * message of a burst, a push for every message, collapsed per task. Never the text.
 */
class NewChatMessage extends Notification implements Pushable, ShouldQueue
{
    use Queueable;

    public const TITLE = 'New message';

    public int $tries = 3;

    public function __construct(
        public readonly string $taskUlid,
        public readonly string $taskTitle,
        public readonly bool $firstUnread,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->firstUnread ? ['database', FcmChannel::class] : [FcmChannel::class];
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
        return NotificationKind::NewMessage->value;
    }

    /**
     * @return array{kind: string, title: string, body: string, task_ulid: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => NotificationKind::NewMessage->value,
            'title' => self::TITLE,
            'body' => "New message about \"{$this->taskTitle}\"",
            'task_ulid' => $this->taskUlid,
        ];
    }

    public function toPush(object $notifiable): PushMessage
    {
        $data = $this->toArray($notifiable);

        return new PushMessage(
            $data['title'],
            $data['body'],
            ['kind' => $data['kind'], 'task_ulid' => $this->taskUlid, 'notification_id' => $this->id],
            "chat.{$this->taskUlid}",
        );
    }
}
