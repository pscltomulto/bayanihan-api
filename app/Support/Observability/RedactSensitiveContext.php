<?php

namespace App\Support\Observability;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Scrubs every log line before a handler writes it (decision 0010, Q7). An
 * exception in the context becomes its scrubbed text: its message and trace
 * could carry query bindings or arguments.
 */
class RedactSensitiveContext implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $exception = $record->context['exception'] ?? null;

        return $record->with(
            message: $exception instanceof QueryException && $record->message === $exception->getMessage()
                ? Scrubber::scrubQueryException($exception)
                : Scrubber::scrubString($record->message),
            context: Scrubber::scrubArray($record->context),
            extra: Scrubber::scrubArray($record->extra),
        );
    }
}
