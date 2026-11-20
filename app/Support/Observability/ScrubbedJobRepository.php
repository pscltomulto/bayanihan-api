<?php

namespace App\Support\Observability;

use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Repositories\RedisJobRepository;

class ScrubbedJobRepository extends RedisJobRepository
{
    public function failed($exception, $connection, $queue, JobPayload $payload)
    {
        parent::failed(new ScrubbedFailure($exception), $connection, $queue, $payload);
    }
}
