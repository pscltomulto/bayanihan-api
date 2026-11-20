<?php

namespace App\Support\Observability;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Scrubs every log line before a handler writes it (decision 0010, Q7). An
 * exception in the context becomes its scrubbed text: its message and trace
 * could carry query bindings or arguments.
 */
class RedactSensitiveContext implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = array_map(fn (mixed $value) => $value instanceof Throwable ? $this->describe($value) : $value, $record->context);

        return $record->with(
            message: Scrubber::scrubString($record->message),
            context: Scrubber::scrubArray($context),
            extra: Scrubber::scrubArray($record->extra),
        );
    }

    private function describe(Throwable $exception): string
    {
        return sprintf(
            "[object] (%s(code: %s): %s at %s:%d)\n[stacktrace]\n%s",
            $exception::class,
            $exception->getCode(),
            Scrubber::scrubThrowable($exception),
            $exception->getFile(),
            $exception->getLine(),
            Scrubber::scrubString($exception->getTraceAsString()),
        );
    }
}
