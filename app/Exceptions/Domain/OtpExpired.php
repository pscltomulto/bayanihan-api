<?php

namespace App\Exceptions\Domain;

/**
 * The sign-in code has expired.
 */
class OtpExpired extends DomainException
{
    public function __construct(string $message = 'That code has expired. Request a new one.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'OTP_EXPIRED';
    }

    public function status(): int
    {
        return 422;
    }
}
