<?php

namespace App\Exceptions\Domain;

/**
 * A named limiter refused the request and the client is told which one
 * (errors.limit), e.g. chat_text or chat_photo.
 */
class TooManyRequests extends DomainException
{
    /**
     * @param  array<string, mixed>  $limiterHeaders  the limiter's Retry-After and X-RateLimit-* headers
     */
    public function __construct(public readonly string $limit, private readonly array $limiterHeaders)
    {
        parent::__construct('Too many requests.');
    }

    public function errorCode(): string
    {
        return 'TOO_MANY_REQUESTS';
    }

    public function status(): int
    {
        return 429;
    }

    public function errors(): array
    {
        return ['limit' => $this->limit];
    }

    public function headers(): array
    {
        return array_map(fn (mixed $value) => (string) $value, $this->limiterHeaders);
    }
}
