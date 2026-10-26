<?php

namespace App\Http\Requests\Api\V1\Concerns;

/**
 * Marks a GET request's rules as query parameters for Scribe (without it
 * Scribe lists them as body fields); the controller docblock describes them.
 */
trait HasQueryParameters
{
    /**
     * @return array<string, mixed>
     */
    public function queryParameters(): array
    {
        return [];
    }
}
