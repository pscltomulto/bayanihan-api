<?php

namespace App\Support\Observability;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * Laravel reads a channel's 'processors' only for the monolog driver; this tap
 * applies them to the single, daily and other built-in drivers too.
 */
class PushChannelProcessors
{
    public function __invoke(Logger $logger, string $channel): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof Monolog) {
            return;
        }

        foreach ((array) config("logging.channels.{$channel}.processors", []) as $processor) {
            $monolog->pushProcessor(app()->make($processor['processor'] ?? $processor, $processor['with'] ?? []));
        }
    }
}
