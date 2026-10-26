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

    /**
     * Extra details rendered as the envelope's "errors" object ({} when empty).
     *
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        return [];
    }

    /**
     * HTTP headers sent with the rendered error, e.g. Retry-After.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return [];
    }
}
