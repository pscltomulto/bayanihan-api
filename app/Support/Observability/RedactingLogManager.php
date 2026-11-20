<?php

namespace App\Support\Observability;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;

/**
 * Laravel builds the emergency logger (used when a channel can't be built)
 * from its path alone, ignoring the channel's processors.
 */
class RedactingLogManager extends LogManager
{
    /**
     * Keeps the drivers packages registered (Sentry's) and the channels
     * already built: the manager is resolved before the app's providers run.
     */
    public static function from(LogManager $manager): self
    {
        $redacting = new self($manager->app);

        foreach (get_object_vars($manager) as $property => $value) {
            $redacting->{$property} = $value;
        }

        return $redacting;
    }

    protected function createEmergencyLogger()
    {
        $logger = parent::createEmergencyLogger();
        $monolog = $logger instanceof Logger ? $logger->getLogger() : null;

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new RedactSensitiveContext);
        }

        return $logger;
    }
}
