<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use Illuminate\Notifications\Notification;

/**
 * Tells an existing user their account was just signed in, so a recycled SIM
 * taking over the number gets noticed (decision 0003, A).
 */
class NewSignIn extends Notification
{
    public function __construct(private readonly string $tokenName) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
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
            'body' => "Your account was just signed in on \"{$this->tokenName}\". If this wasn't you, sign out of all devices.",
        ];
    }
}
