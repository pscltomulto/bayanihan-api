<?php

namespace App\Support\Observability;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\QueryException;
use Illuminate\Support\LazyCollection;
use JsonSerializable;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Throwable;

/**
 * Replaces personal data with [redacted] before it leaves the process
 * (decision 0010, Q7). The before_* methods are Sentry's hooks, static so the
 * config stays cacheable.
 */
final class Scrubber
{
    public const REDACTED = '[redacted]';

    public const PH_MOBILE = '/(?<!\d)(\+?63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)/';

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function scrubArray(array $data): array
    {
        foreach ($data as $key => $value) {
            $value = $value instanceof Throwable ? self::describe($value) : self::toPlain($value);

            $data[$key] = match (true) {
                is_string($key) && SensitiveKeys::matches($key) => self::REDACTED,
                is_array($value) => self::scrubArray($value),
                is_string($value) => self::scrubString($value),
                default => $value,
            };
        }

        return $data;
    }

    /**
     * Logging must never drain a lazy source or fail because an accessor throws.
     */
    private static function toPlain(mixed $value): mixed
    {
        if ($value instanceof LazyCollection) {
            return '['.$value::class.']';
        }

        try {
            return match (true) {
                $value instanceof Arrayable => $value->toArray(),
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                default => $value,
            };
        } catch (Throwable) {
            return '['.$value::class.']';
        }
    }

    public static function scrubString(string $value): string
    {
        $keys = implode('|', array_map(fn (string $key) => preg_quote($key, '/'), SensitiveKeys::KEYS));

        return (string) preg_replace(
            [
                '/(\(Connection: [^)]*?, SQL: ).*\)\s*$/s',
                "/(Duplicate entry ')(.*?)(' for key)/s",
                '/\b(Bearer\s+)[^\s"\',;]+/i',
                '/(^|[?&;\s])('.SensitiveKeys::PATTERN.'|'.$keys.')=[^&#\s]*/i',
                '/\bPOINT\s*\(\s*-?\d[\d.,\s-]*\)/i',
                self::PH_MOBILE,
            ],
            ['$1'.self::REDACTED.')', '$1'.self::REDACTED.'$3', '$1'.self::REDACTED, '$1$2='.self::REDACTED, 'POINT('.self::REDACTED.')', self::REDACTED],
            $value,
        );
    }

    /**
     * The driver's message with values masked, then the SQL with its ? placeholders.
     */
    public static function scrubQueryException(QueryException $exception): string
    {
        $driver = $exception->getPrevious()?->getMessage() ?? '';

        return self::scrubString($driver).' (Connection: '.$exception->getConnectionName().', SQL: '.$exception->getSql().')';
    }

    public static function scrubThrowable(Throwable $exception): string
    {
        return $exception instanceof QueryException ? self::scrubQueryException($exception) : self::scrubString($exception->getMessage());
    }

    /**
     * Its message and trace could carry query bindings or call arguments.
     */
    public static function describe(Throwable $exception): string
    {
        $parts = [];

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $parts[] = sprintf(
                "[object] (%s(code: %s): %s at %s:%d)\n[stacktrace]\n%s",
                $current::class,
                $current->getCode(),
                self::scrubThrowable($current),
                $current->getFile(),
                $current->getLine(),
                self::scrubString($current->getTraceAsString()),
            );
        }

        return implode("\n\n[previous exception] ", $parts);
    }

    public static function beforeSend(Event $event, ?EventHint $hint): Event
    {
        $message = $event->getMessage();

        if ($message !== null) {
            $event->setMessage(self::scrubString($message), self::scrubArray($event->getMessageParams()), $event->getMessageFormatted() === null ? null : self::scrubString($event->getMessageFormatted()));
        }

        $thrown = [];

        for ($exception = $hint?->exception; $exception !== null; $exception = $exception->getPrevious()) {
            $thrown[$exception->getMessage()] = self::scrubThrowable($exception);
        }

        $stacktraces = [$event->getStacktrace()];

        foreach ($event->getExceptions() as $bag) {
            $bag->setValue($thrown[$bag->getValue()] ?? self::scrubString($bag->getValue()));
            $stacktraces[] = $bag->getStacktrace();
        }

        foreach (array_filter($stacktraces) as $stacktrace) {
            foreach ($stacktrace->getFrames() as $frame) {
                $frame->setVars([]);
            }
        }

        $request = $event->getRequest();
        unset($request['data'], $request['cookies']);
        $event->setRequest(self::scrubArray($request));
        $event->setExtra(self::scrubArray($event->getExtra()));
        $event->setTags(array_map('strval', self::scrubArray($event->getTags())));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, self::scrubArray($context));
        }

        $user = $event->getUser();

        if ($user !== null) {
            $event->setUser(UserDataBag::createFromArray(array_filter(['id' => $user->getId()]) + self::scrubArray($user->getMetadata())));
        }

        $event->setBreadcrumb(array_map(self::beforeBreadcrumb(...), $event->getBreadcrumbs()));

        return $event;
    }

    public static function beforeSendTransaction(Event $event, ?EventHint $hint): Event
    {
        return self::beforeSend($event, $hint);
    }

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $metadata = $breadcrumb->getMetadata();
        unset($metadata['bindings']);
        $message = $breadcrumb->getMessage();

        return new Breadcrumb(
            $breadcrumb->getLevel(),
            $breadcrumb->getType(),
            $breadcrumb->getCategory(),
            $message === null ? null : self::scrubString($message),
            self::scrubArray($metadata),
            $breadcrumb->getTimestamp(),
        );
    }
}
