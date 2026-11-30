<?php

namespace App\Exceptions\Domain;

/**
 * Push devices are registered by token clients only: the web app has no push
 * yet, and a device without a token would survive the session's sign-out.
 */
class WebPushNotAvailable extends DomainException
{
    public function __construct(string $message = 'Push notifications are not available in the web app yet.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'WEB_PUSH_NOT_AVAILABLE';
    }

    public function status(): int
    {
        return 403;
    }
}
