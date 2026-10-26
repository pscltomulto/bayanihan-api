<?php

namespace App\Exceptions\Domain;

/**
 * The sign-in code was locked after too many wrong attempts.
 */
class OtpLocked extends DomainException
{
    /**
     * @param  int|null  $retryAfter  seconds until the locked code expires
     */
    public function __construct(public readonly ?int $retryAfter = null, string $message = 'Too many wrong codes. Request a new one.')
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

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->retryAfter === null ? [] : ['Retry-After' => (string) $this->retryAfter];
    }
}
