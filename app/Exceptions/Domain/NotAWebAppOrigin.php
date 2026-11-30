<?php

namespace App\Exceptions\Domain;

/**
 * GET /auth/csrf only serves the web app's origins (FRONTEND_URLS); any other
 * caller has no session to protect.
 */
class NotAWebAppOrigin extends DomainException
{
    public function __construct(string $message = 'This request does not come from the web app.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'NOT_A_WEB_APP_ORIGIN';
    }

    public function status(): int
    {
        return 403;
    }
}
