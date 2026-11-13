<?php

namespace App\Http\Requests\Api\V1\Concerns;

use Closure;
use Illuminate\Validation\Validator;

trait ChecksIdempotencyKey
{
    /**
     * The Idempotency-Key header is checked here rather than in rules() so it is
     * never mistaken for a body field (errors go under idempotency_key).
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $key = $this->header('Idempotency-Key');

            if (! is_string($key) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
                $validator->errors()->add('idempotency_key', 'Send an Idempotency-Key header of 8 to 64 letters, digits, dashes or underscores.');
            }
        }];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }
}
