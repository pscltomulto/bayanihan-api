<?php

namespace App\Exceptions\Domain;

/**
 * The sign-in code was locked after too many wrong attempts.
 */
class OtpLocked extends DomainException
{
    public function __construct(string $message = 'Too many wrong codes. Request a new one.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'OTP_LOCKED';
    }

    public function status(): int
    {
        return 429;
    }
}
