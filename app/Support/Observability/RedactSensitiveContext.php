<?php

namespace App\Support\Observability;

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
        return $record->with(
            message: Scrubber::scrubString($record->message),
            context: Scrubber::scrubArray($record->context),
            extra: Scrubber::scrubArray($record->extra),
        );
    }
}
