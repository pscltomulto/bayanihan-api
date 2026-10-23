<?php

namespace App\Exceptions\Domain;

use RuntimeException;

abstract class DomainException extends RuntimeException
{
    /**
     * Stable SNAKE_CASE code sent to API clients.
     */
    abstract public function errorCode(): string;

    /**
     * HTTP status used when the exception is rendered by the API.
     */
    public function status(): int
    {
        return 409;
    }
}
