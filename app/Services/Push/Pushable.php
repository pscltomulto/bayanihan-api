<?php

namespace App\Services\Push;

/**
 * A notification that FcmChannel can send.
 */
interface Pushable
{
    public function toPush(object $notifiable): PushMessage;
}
