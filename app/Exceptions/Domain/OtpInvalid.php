<?php

namespace App\Exceptions\Domain;

/**
 * The sign-in code is wrong, already used, or was never issued for this phone.
 * attempts_left is only sent for a wrong guess against a live code.
 */
class OtpInvalid extends DomainException
{
    public function __construct(public readonly ?int $attemptsLeft = null, string $message = 'That code is not right.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'OTP_INVALID';
    }

    public function status(): int
    {
        return 422;
    }

    /**
     * @return array{attempts_left?: int}
     */
    public function errors(): array
    {
        return $this->attemptsLeft === null ? [] : ['attempts_left' => $this->attemptsLeft];
    }
}
