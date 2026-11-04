<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Enums\StandingReason;
use App\Notifications\Channels\FcmChannel;
use App\Services\Push\Pushable;
use App\Services\Push\PushMessage;
use App\Services\StandingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class StandingLowered extends Notification implements Pushable, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public const TITLE = 'Standing lowered';

    public function __construct(
        public readonly StandingReason $reason,
        public readonly int $standing,
        public readonly ?string $taskUlid,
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
        return NotificationKind::StandingLowered->value;
    }

    /**
     * @return array{kind: string, title: string, body: string, task_ulid: string|null, reason: string, standing: int}
     */
    public function toArray(object $notifiable): array
    {
        $what = match ($this->reason) {
            StandingReason::PosterCancelled => 'You cancelled a task people had applied to.',
            StandingReason::WorkerDropout => 'You dropped out of a task after being picked.',
        };

        return [
            'kind' => NotificationKind::StandingLowered->value,
            'title' => self::TITLE,
            'body' => $what.' Your standing is now '.$this->standing.' of '.StandingService::MAX.'.',
            'task_ulid' => $this->taskUlid,
            'reason' => $this->reason->value,
            'standing' => $this->standing,
        ];
    }

    public function toPush(object $notifiable): PushMessage
    {
        $data = $this->toArray($notifiable);

        return new PushMessage($data['title'], $data['body'], array_filter(
            ['kind' => $data['kind'], 'task_ulid' => $this->taskUlid, 'notification_id' => $this->id],
            fn (?string $value) => $value !== null,
        ));
    }
}
