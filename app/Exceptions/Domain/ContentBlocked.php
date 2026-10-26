<?php

namespace App\Exceptions\Domain;

/**
 * The text holds a blocked word. Only the field names are reported, never the word.
 */
class ContentBlocked extends DomainException
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(public readonly array $fields, string $message = 'This post contains words that are not allowed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CONTENT_BLOCKED';
    }

    public function status(): int
    {
        return 422;
    }

    public function errors(): array
    {
        return ['fields' => $this->fields];
    }
}
