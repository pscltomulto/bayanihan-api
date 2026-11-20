<?php

namespace App\Support\Observability;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;

class ScrubbedFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        return parent::log($connection, $queue, $payload, new ScrubbedFailure($exception));
    }
}
