<?php

namespace App\Support\Observability;

use RuntimeException;
use Throwable;

/**
 * Stands in for a failed job's exception in failed_jobs and Horizon's failed
 * store, which keep its full text and context for a week or more.
 */
final class ScrubbedFailure extends RuntimeException
{
    private readonly string $text;

    /** @var array<array-key, mixed> */
    private readonly array $scrubbedContext;

    public function __construct(Throwable $exception)
    {
        parent::__construct(Scrubber::scrubThrowable($exception), (int) $exception->getCode());

        $this->text = Scrubber::describe($exception);
        $this->scrubbedContext = method_exists($exception, 'context') ? Scrubber::scrubArray((array) $exception->context()) : [];
    }

    public function __toString(): string
    {
        return $this->text;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function context(): array
    {
        return $this->scrubbedContext;
    }
}
