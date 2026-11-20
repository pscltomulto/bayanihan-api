<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Channels\FcmChannel;
use App\Services\Push\Pushable;
use App\Services\Push\PushMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells an existing user their account was just signed in, so a recycled SIM
 * taking over the number gets noticed (decision 0003, A).
 */
class NewSignIn extends Notification implements Pushable, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const BODY = "Your account was just signed in on a new device. If this wasn't you, sign out of all devices.";

    public int $tries = 3;

    public function __construct(private readonly string $tokenName)
    {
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
        return NotificationKind::NewSignIn->value;
    }

    /**
     * @return array{kind: string, title: string, body: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => NotificationKind::NewSignIn->value,
            'title' => 'New sign-in',
            'body' => self::BODY.' Device: "'.$this->tokenName.'"',
        ];
    }

    public function toPush(object $notifiable): PushMessage
    {
        $data = $this->toArray($notifiable);

        return new PushMessage($data['title'], $data['body'], ['kind' => $data['kind'], 'notification_id' => $this->id]);
    }
}
